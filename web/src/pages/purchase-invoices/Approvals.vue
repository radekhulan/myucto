<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute } from 'vue-router'
import {
  approvalErrorMessage,
  purchaseApprovalsApi,
  type PurchaseApprovalRow,
  type PurchaseWorkQueueState,
} from '@/api/purchaseApprovals'
import { purchaseInvoicesApi } from '@/api/purchaseInvoices'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { usePurchaseApprovalCount } from '@/composables/usePurchaseApprovalCount'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { getWindowSupplierScope } from '@/workspace/supplierContext'
import { ICONS, btnFilled, btnFilledSm, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import ApprovalStatusBadge from '@/components/purchase/ApprovalStatusBadge.vue'
import ApprovalCompanyOverview from '@/components/purchase/ApprovalCompanyOverview.vue'
import PurchaseApprovalNotificationSettings from '@/components/purchase/PurchaseApprovalNotificationSettings.vue'
import ApprovalOtherWork from '@/components/purchase/ApprovalOtherWork.vue'
import ApprovalWorkQueue from '@/components/purchase/ApprovalWorkQueue.vue'
import ProcurementTasks from '@/components/procurement/ProcurementTasks.vue'
import ProcurementAlertsLink from '@/components/procurement/ProcurementAlertsLink.vue'
import PurchaseApprovalDiscussion from '@/components/purchase/PurchaseApprovalDiscussion.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Modal from '@/components/ui/Modal.vue'
import PdfFrame from '@/components/documents/PdfFrame.vue'

/**
 * Schvalovací schránka (F6): doklady, které čekají na rozhodnutí odpovědné osoby střediska.
 * Schvalovatel vidí jen své doklady (`scope=mine`), účetní může přepnout na všechny.
 */
const { t } = useI18n()
const route = useRoute()
const toast = useToast()
const auth = useAuthStore()
const suppliers = useSupplierStore()
const count = usePurchaseApprovalCount()
const canApprove = computed(() => auth.canRead('purchase_invoices.approve'))
const canSwitchCompany = computed(() => suppliers.hasMultiple && !getWindowSupplierScope())

type ApprovalTab = 'pending' | 'decided' | PurchaseWorkQueueState
const tab = ref<ApprovalTab>('pending')
const personalTabs = ['pending', 'decided'] as const
const queueTabs = ['intervention', 'waiting', 'accountant', 'discussion', 'payment', 'done'] as const
const tabs = computed<readonly ApprovalTab[]>(() => {
  if (count.canWorkQueue.value) return canApprove.value ? ['pending', ...queueTabs, 'decided'] : queueTabs
  return canApprove.value ? personalTabs : []
})
const workQueueTab = computed<PurchaseWorkQueueState | null>(() =>
  tab.value === 'pending' || tab.value === 'decided' || !count.canWorkQueue.value ? null : tab.value)
const linkedQueueDue = computed(() => route.query.due === 'overdue' ? 'overdue' : undefined)
const scope = ref<'mine' | 'all'>('mine')
const rows = ref<PurchaseApprovalRow[]>([])
const page = ref(1)
const pages = ref(1)
const total = ref(0)
const loading = ref(true)
const failed = ref(false)
const busyId = ref<number | null>(null)
const previewId = ref<number | null>(null)
const discussionInvoice = ref<number | null>(null)
const companyOverview = ref(false)
const otherWork = ref(false)

/** Účetní (právo zápisu přijatých faktur) smí vidět všechny doklady a připomínat. */
const isAccountant = computed(() => auth.canWrite('purchase_invoices'))
const canRemindInQueue = computed(() => auth.canWrite('purchase_invoices.transition'))
const canOpenInvoice = computed(() => auth.canRead('purchase_invoices'))
const myId = computed(() => auth.user?.id ?? 0)

let seq = 0
async function load(): Promise<void> {
  const status = tab.value
  if ((status !== 'pending' && status !== 'decided') || !canApprove.value) return
  const current = ++seq
  loading.value = true
  failed.value = false
  previewId.value = null
  try {
    const res = await purchaseApprovalsApi.list({
      status,
      scope: isAccountant.value && !count.managedEnabled.value ? scope.value : 'mine',
      page: page.value,
    })
    if (current !== seq) return
    rows.value = res.data
    pages.value = res.meta.pages || 1
    total.value = res.meta.total
  } catch {
    if (current === seq) failed.value = true
  } finally {
    if (current === seq) loading.value = false
  }
}

onMounted(() => {
  void count.refresh().then(() => { if (!canApprove.value && !count.canWorkQueue.value) loading.value = false })
  void load()
})
watch(count.canWorkQueue, (allowed) => {
  if (allowed && !canApprove.value) tab.value = 'intervention'
  if (!allowed && tab.value !== 'pending' && tab.value !== 'decided') tab.value = 'pending'
}, { immediate: true })
watch([() => route.query.work, count.canWorkQueue], ([work, canWorkQueue]) => {
  if (canWorkQueue && queueTabs.some(key => key === work)) tab.value = work as PurchaseWorkQueueState
}, { immediate: true })
watch([() => route.query.question_invoice, count.managedEnabled], ([question, enabled]) => {
  const id = Number(typeof question === 'string' && /^\d+$/.test(question) ? question : 0)
  if (enabled && Number.isSafeInteger(id) && id > 0) discussionInvoice.value = id
}, { immediate: true })
watch([tab, scope], () => {
  page.value = 1
  void load()
})

function goToPage(next: number): void {
  if (next < 1 || next > pages.value) return
  page.value = next
  void load()
}

function canDecide(row: PurchaseApprovalRow): boolean {
  return row.status === 'pending' && row.approver.id === myId.value
    && (!count.managedEnabled.value || auth.canRead('purchase_invoices.approve'))
}
function canRemind(row: PurchaseApprovalRow): boolean {
  return row.status === 'pending' && isAccountant.value && !row.workflow_step?.app_only
    && (!count.managedEnabled.value || canRemindInQueue.value)
}
function canPreview(row: PurchaseApprovalRow): boolean {
  return row.invoice.has_pdf && (!count.managedEnabled.value || canOpenInvoice.value)
}
function approveLabel(row: PurchaseApprovalRow): string {
  return t(count.managedEnabled.value
    ? (row.dimension_value?.id ? 'flow_inbox.approve_share' : 'flow_inbox.approve_document')
    : 'purchase_approval.action.approve')
}

function togglePreview(row: PurchaseApprovalRow): void {
  previewId.value = previewId.value === row.id ? null : row.id
}
function pdfSrc(row: PurchaseApprovalRow): string {
  return `${purchaseInvoicesApi.pdfUrl(row.purchase_invoice_id, true)}#view=FitH`
}

async function afterDecision(): Promise<void> {
  void count.refresh()
  await load()
}

async function approve(row: PurchaseApprovalRow): Promise<void> {
  if (busyId.value !== null) return
  busyId.value = row.id
  try {
    const res = await purchaseApprovalsApi.decide(row.id, { decision: 'approve' })
    const key = res.invoice_approval_status === 'approved'
      ? (count.managedEnabled.value && res.invoice.status === 'draft' ? 'flow_inbox.approved_waiting'
          : row.workflow_step ? 'purchase_approval.workflow.approved_complete' : 'purchase_approval.toast.approved_all')
      : 'purchase_approval.toast.approved'
    toast.success(t(key))
    await afterDecision()
  } catch (e) {
    toast.error(approvalErrorMessage(e, t))
  } finally {
    busyId.value = null
  }
}

async function remind(row: PurchaseApprovalRow): Promise<void> {
  if (busyId.value !== null) return
  busyId.value = row.id
  try {
    await purchaseApprovalsApi.remind(row.id)
    toast.success(t('purchase_approval.toast.reminded'))
  } catch (e) {
    toast.error(approvalErrorMessage(e, t))
  } finally {
    busyId.value = null
  }
}

// ── Zamítnutí s povinným důvodem ─────────────────────────────────────────────
const rejectTarget = ref<PurchaseApprovalRow | null>(null)
const rejectReason = ref('')
const rejectError = ref('')
const reasonAction = ref<'reject' | 'return'>('reject')

function openReject(row: PurchaseApprovalRow, action: 'reject' | 'return' = 'reject'): void {
  reasonAction.value = action
  rejectTarget.value = row
  rejectReason.value = ''
  rejectError.value = ''
}

async function confirmReject(): Promise<void> {
  const row = rejectTarget.value
  if (!row || busyId.value !== null) return
  const reason = rejectReason.value.trim()
  if (!reason) {
    rejectError.value = t(reasonAction.value === 'return' ? 'purchase_approval.workflow.return_reason_required' : 'purchase_approval.reject_dialog.reason_required')
    return
  }
  busyId.value = row.id
  try {
    await purchaseApprovalsApi.decide(row.id, { decision: reasonAction.value, comment: reason })
    toast.success(t(reasonAction.value === 'return' ? 'purchase_approval.workflow.returned_toast' : 'purchase_approval.toast.rejected'))
    rejectTarget.value = null
    await afterDecision()
  } catch (e) {
    rejectError.value = approvalErrorMessage(e, t)
  } finally {
    busyId.value = null
  }
}
</script>

<template>
  <div>
    <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
      <div>
        <h1 class="text-2xl font-semibold">{{ t(count.managedEnabled.value ? 'flow_inbox.title' : 'purchase_approval.title') }}</h1>
        <p v-if="!count.managedEnabled.value" class="text-sm text-neutral-500 mt-1 max-w-3xl">{{ t('purchase_approval.subtitle') }}</p>
      </div>
      <div v-if="count.managedEnabled.value" class="flex flex-wrap gap-2">
        <ProcurementAlertsLink v-if="count.procurementAlertsEnabled?.value && auth.canRead('purchase_invoices')" />
        <RouterLink v-if="count.canWorkQueue.value && auth.canRead('documents.inbox')" :to="{ name: 'purchase-invoice-submissions' }" :class="btnOutlineSm('neutral')">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.clipboardCheck" /></svg>
          {{ t('flow_inbox.intake') }}
        </RouterLink>
        <button v-if="canSwitchCompany" type="button" :class="btnOutlineSm('neutral')" @click="companyOverview = true">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.table" /></svg>
          {{ t('flow_inbox.companies.title') }}
        </button>
        <button v-if="auth.canRead('stock') || auth.canRead('documents.requests') || auth.canRead('documents.messages')"
          type="button" :class="btnOutlineSm('neutral')" data-test="approval-other-work-open" @click="otherWork = true">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.clipboardCheck" /></svg>
          {{ t('flow_inbox.other_work.title') }}
        </button>
      </div>
    </div>

    <div data-test="approvals-filters" class="flex flex-wrap items-center justify-between gap-3 border-b border-neutral-200 mb-4 max-md:gap-2"
      :class="{ 'max-md:flex-nowrap': !count.managedEnabled.value }">
      <div class="flex flex-wrap gap-2 max-md:gap-1 max-md:min-w-0" :class="{ 'max-md:flex-nowrap': !count.managedEnabled.value }" role="tablist">
        <button v-for="key in tabs" :key="key" type="button" role="tab"
                :aria-selected="tab === key"
                class="px-3 py-2 text-sm font-medium border-b-2 -mb-px whitespace-nowrap max-md:min-h-11 max-md:px-2"
                :class="tab === key ? 'border-primary-600 text-primary-700' : 'border-transparent text-neutral-500 hover:text-neutral-700'"
                :data-test="`approvals-tab-${key}`"
                @click="tab = key">
          {{ t(`${count.managedEnabled.value ? 'flow_inbox' : 'purchase_approval'}.tabs.${key}`) }}
          <span v-if="key === 'pending' && count.pending.value > 0"
                class="ml-1 inline-flex items-center justify-center min-w-5 h-5 px-1.5 rounded-full bg-primary-600 text-white text-xs tabular-nums">{{ count.pending.value }}</span>
        </button>
      </div>
      <div v-if="isAccountant && !count.managedEnabled.value" class="flex flex-wrap gap-2 pb-2 max-md:flex-nowrap max-md:shrink-0 max-md:gap-1 max-md:pb-1" role="group" data-test="approvals-scope">
        <button v-for="key in (['mine', 'all'] as const)" :key="key" type="button"
                :class="scope === key ? btnFilledSm('primary') : btnOutlineSm('neutral')"
                class="max-md:h-10 max-md:px-2.5"
                :aria-pressed="scope === key"
                :title="t(`purchase_approval.scope.${key}`)"
                :data-test="`approvals-scope-${key}`"
                @click="scope = key">
          <svg class="w-3.5 h-3.5 max-md:w-4 max-md:h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="key === 'mine' ? ICONS.user : ICONS.table" /></svg>
          <span>{{ t(`purchase_approval.scope.${key}`) }}</span>
        </button>
      </div>
    </div>

    <ProcurementTasks v-if="tab === 'pending' && canApprove && count.procurementEnabled?.value" @decided="count.refresh(true)" />
    <ApprovalWorkQueue v-if="workQueueTab" :key="workQueueTab" :state="workQueueTab" :can-remind="canRemindInQueue" :initial-due="linkedQueueDue" />
    <div v-else-if="loading && rows.length === 0" class="py-8 text-center text-sm text-neutral-500">{{ t('common.loading') }}</div>
    <EmptyState v-else-if="failed" variant="failed" boxed @action="load" />
    <p v-else-if="!rows.length && tab === 'pending' && count.procurementEnabled?.value" class="text-sm text-neutral-500">
      {{ t('procurement.tasks.no_invoices') }}
    </p>
    <EmptyState v-else-if="rows.length === 0" boxed icon="checkCircle"
      :title="t(tab === 'pending' ? 'purchase_approval.empty_pending' : 'purchase_approval.empty_decided')"
      :message="tab === 'pending' ? t('purchase_approval.empty_pending_hint') : undefined" />

    <template v-else>
      <!-- Desktop: tabulka -->
      <div class="hidden md:block bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-x-auto" data-test="approvals-table">
        <table class="w-full text-sm">
          <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
            <tr>
              <th class="px-3 py-2 text-left font-medium">{{ t('purchase_approval.col.document') }}</th>
              <th class="px-3 py-2 text-left font-medium">{{ t('purchase_approval.col.supplier') }}</th>
              <th class="px-3 py-2 text-left font-medium">{{ t(rows.some(row => row.workflow_step) ? 'purchase_approval.workflow.inbox_column' : 'purchase_approval.col.center') }}</th>
              <th class="px-3 py-2 text-right font-medium whitespace-nowrap">{{ t('purchase_approval.col.amount') }}</th>
              <th v-if="scope === 'all' || tab === 'decided'" class="px-3 py-2 text-left font-medium">{{ t('purchase_approval.col.approver') }}</th>
              <th class="px-3 py-2 text-left font-medium whitespace-nowrap">{{ t(tab === 'pending' ? 'purchase_approval.col.requested' : 'purchase_approval.col.decided') }}</th>
              <th class="px-3 py-2 text-left font-medium">{{ t('purchase_approval.col.status') }}</th>
              <th class="px-3 py-2 text-right font-medium">{{ t('purchase_approval.col.actions') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <template v-for="row in rows" :key="row.id">
              <tr class="align-top" :data-test="`approval-row-${row.id}`">
                <td class="px-3 py-2.5">
                  <RouterLink v-if="canOpenInvoice" :to="`/purchase-invoices/${row.purchase_invoice_id}`" class="font-mono text-primary-700 hover:underline">
                    {{ row.invoice.document_number || `#${row.purchase_invoice_id}` }}
                  </RouterLink>
                  <span v-else class="font-mono">{{ row.invoice.document_number || `#${row.purchase_invoice_id}` }}</span>
                  <div class="text-xs text-neutral-500">{{ formatDate(row.invoice.issue_date) }}</div>
                  <div v-if="count.managedEnabled.value && row.invoice.due_date" class="text-xs text-neutral-600">{{ t('flow_inbox.due_on', { date: formatDate(row.invoice.due_date) }) }}</div>
                </td>
                <td class="px-3 py-2.5">{{ row.invoice.supplier_name }}</td>
                <td class="px-3 py-2.5">
                  <template v-if="row.workflow_step">
                    <div class="font-medium">{{ row.workflow_step.name }}</div>
                    <div class="text-xs text-neutral-500">
                      {{ t('purchase_approval.workflow.step_number', { n: row.workflow_step.stage + 1 }) }}
                      <template v-if="row.dimension_value?.name"> · {{ row.dimension_value.name }}</template>
                    </div>
                  </template>
                  <template v-else>
                    <div>{{ row.dimension_value?.name }}</div>
                    <div v-if="row.dimension_value?.type_name" class="text-xs text-neutral-500">{{ row.dimension_value.type_name }}</div>
                  </template>
                </td>
                <td class="px-3 py-2.5 text-right font-mono whitespace-nowrap">
                  {{ formatMoney(row.amount_czk, 'CZK') }}
                  <div class="text-xs text-neutral-500">{{ formatMoney(row.invoice.total_with_vat, row.invoice.currency) }}</div>
                </td>
                <td v-if="scope === 'all' || tab === 'decided'" class="px-3 py-2.5">{{ row.approver.name }}</td>
                <td class="px-3 py-2.5 whitespace-nowrap text-neutral-600">
                  {{ formatDate(tab === 'pending' ? row.requested_at : (row.decided_at ?? row.requested_at)) }}
                </td>
                <td class="px-3 py-2.5">
                  <ApprovalStatusBadge :status="row.status" />
                  <p v-if="row.comment" class="text-xs text-neutral-600 mt-1 max-w-xs whitespace-pre-wrap">{{ row.comment }}</p>
                </td>
                <td class="px-3 py-2.5">
                  <div class="flex flex-wrap justify-end gap-1.5">
                    <button v-if="canPreview(row)" type="button" :class="btnOutlineSm('neutral')" data-test="approval-preview" @click="togglePreview(row)">
                      <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="previewId === row.id ? ICONS.eyeOff : ICONS.eye" /></svg>
                      {{ previewId === row.id ? t('purchase_approval.action.hide_preview') : t('purchase_approval.action.preview') }}
                    </button>
                    <button v-if="canRemind(row)" type="button" :disabled="busyId !== null" :class="btnOutlineSm('neutral')" data-test="approval-remind" @click="remind(row)">
                      <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.bell" /></svg>
                      {{ t('purchase_approval.action.remind') }}
                    </button>
                    <button v-if="canDecide(row)" type="button" :disabled="busyId !== null" :class="btnOutlineSm('danger')" data-test="approval-reject" @click="openReject(row)">
                      <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
                      {{ t('purchase_approval.action.reject') }}
                    </button>
                    <button v-if="canDecide(row) && row.workflow_step" type="button" :disabled="busyId !== null" :class="btnOutlineSm('warning')" data-test="approval-return" @click="openReject(row, 'return')">
                      <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.uturn" /></svg>
                      {{ t('purchase_approval.workflow.return') }}
                    </button>
                    <button v-if="canDecide(row) && count.managedEnabled.value" type="button" :class="btnOutlineSm('neutral')" @click="discussionInvoice = row.purchase_invoice_id">
                      <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.clipboardCheck" /></svg>
                      {{ t('flow_inbox.discussion.open_action') }}
                    </button>
                    <button v-if="canDecide(row)" type="button" :disabled="busyId !== null" :class="btnFilledSm('success')" data-test="approval-approve" @click="approve(row)">
                      <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                      {{ approveLabel(row) }}
                    </button>
                  </div>
                </td>
              </tr>
              <tr v-if="previewId === row.id">
                <td :colspan="scope === 'all' || tab === 'decided' ? 8 : 7" class="p-0 bg-neutral-50">
                  <PdfFrame :src="pdfSrc(row)" :title="t('purchase_approval.action.preview')" class="block w-full h-[70vh] border-0" />
                </td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>

      <!-- Mobil: karty -->
      <div class="md:hidden space-y-3" data-test="approvals-cards">
        <div v-for="row in rows" :key="row.id" class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-4 space-y-2" :data-test="`approval-card-${row.id}`">
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
              <RouterLink v-if="canOpenInvoice" :to="`/purchase-invoices/${row.purchase_invoice_id}`" class="font-mono text-primary-700">
                {{ row.invoice.document_number || `#${row.purchase_invoice_id}` }}
              </RouterLink>
              <span v-else class="font-mono">{{ row.invoice.document_number || `#${row.purchase_invoice_id}` }}</span>
              <div class="text-sm text-neutral-700 truncate">{{ row.invoice.supplier_name }}</div>
            </div>
            <ApprovalStatusBadge :status="row.status" />
          </div>
          <div class="flex flex-wrap items-baseline gap-1 text-sm text-neutral-600">
            <span v-if="row.workflow_step" class="font-medium">{{ row.workflow_step.name }} · {{ t('purchase_approval.workflow.step_number', { n: row.workflow_step.stage + 1 }) }}</span>
            <span v-if="row.dimension_value?.name">{{ row.dimension_value.name }}</span>
            <span v-if="scope === 'all' || tab === 'decided'">· {{ row.approver.name }}</span>
          </div>
          <div class="flex items-baseline justify-between gap-2">
            <div class="space-y-0.5">
              <span v-if="count.managedEnabled.value" class="block text-xs text-neutral-600">{{ t('flow_inbox.approval_base', { amount: formatMoney(row.amount_czk, 'CZK') }) }}</span>
              <span v-if="count.managedEnabled.value" class="block text-sm font-semibold">{{ t('flow_inbox.gross_amount', { amount: formatMoney(row.invoice.total_with_vat, row.invoice.currency) }) }}</span>
              <span v-else class="font-mono font-semibold">{{ formatMoney(row.amount_czk, 'CZK') }}</span>
            </div>
            <span class="text-xs text-neutral-500">{{ formatDate(tab === 'pending' ? row.requested_at : (row.decided_at ?? row.requested_at)) }}</span>
          </div>
          <p v-if="count.managedEnabled.value && row.invoice.due_date" class="text-xs text-neutral-600">{{ t('flow_inbox.due_on', { date: formatDate(row.invoice.due_date) }) }}</p>
          <p v-if="row.comment" class="text-xs text-neutral-600 whitespace-pre-wrap">{{ row.comment }}</p>
          <!-- Telefon: Schválit / Zamítnout jako první velká tlačítka (≥ 40 px), náhled a připomenutí pod nimi. -->
          <div class="flex flex-wrap gap-1.5 max-md:grid max-md:grid-cols-2 max-md:gap-2 max-md:[&>*]:h-10 max-md:[&>*]:justify-center" data-test="approval-card-actions">
            <a v-if="canPreview(row)" :href="purchaseInvoicesApi.pdfUrl(row.purchase_invoice_id, true)" target="_blank" rel="noopener" :class="btnOutlineSm('neutral')" class="max-md:order-3">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eye" /></svg>
              {{ t('purchase_approval.action.preview') }}
            </a>
            <button v-if="canRemind(row)" type="button" :disabled="busyId !== null" :class="btnOutlineSm('neutral')" class="max-md:order-3" @click="remind(row)">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.bell" /></svg>
              {{ t('purchase_approval.action.remind') }}
            </button>
            <button v-if="canDecide(row)" type="button" :disabled="busyId !== null"
              :class="[btnOutlineSm('danger'), count.managedEnabled.value ? 'max-md:order-3' : 'max-md:order-2']"
              class="max-md:text-sm" data-test="approval-card-reject" @click="openReject(row)">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
              {{ t('purchase_approval.action.reject') }}
            </button>
            <button v-if="canDecide(row) && row.workflow_step" type="button" :disabled="busyId !== null"
              :class="btnOutlineSm('warning')" class="max-md:order-2 max-md:col-span-2" data-test="approval-card-return" @click="openReject(row, 'return')">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.uturn" /></svg>
              {{ t('purchase_approval.workflow.return') }}
            </button>
            <button v-if="canDecide(row) && count.managedEnabled.value" type="button" :class="btnOutlineSm('neutral')"
              class="max-md:order-3" @click="discussionInvoice = row.purchase_invoice_id">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.clipboardCheck" /></svg>
              {{ t('flow_inbox.discussion.open_action') }}
            </button>
            <button v-if="canDecide(row)" type="button" :disabled="busyId !== null" :class="[btnFilledSm('success'), { 'max-md:col-span-2': count.managedEnabled.value }]" class="max-md:order-1 max-md:text-sm" data-test="approval-card-approve" @click="approve(row)">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
              {{ approveLabel(row) }}
            </button>
          </div>
        </div>
      </div>

      <div v-if="pages > 1" class="flex flex-wrap items-center justify-between gap-2 mt-4 text-sm text-neutral-600">
        <span>{{ page }} / {{ pages }} ({{ total }})</span>
        <div class="flex flex-wrap gap-2">
          <button type="button" :disabled="page <= 1 || loading" :class="btnOutline('neutral')" @click="goToPage(page - 1)">{{ t('common.previous') }}</button>
          <button type="button" :disabled="page >= pages || loading" :class="btnOutline('neutral')" @click="goToPage(page + 1)">{{ t('common.next') }}</button>
        </div>
      </div>
    </template>

    <Modal v-if="discussionInvoice" :title="t('flow_inbox.discussion.title')" width-class="max-w-2xl" @close="discussionInvoice = null">
      <PurchaseApprovalDiscussion :invoice-id="discussionInvoice" />
    </Modal>
    <PurchaseApprovalNotificationSettings v-if="canApprove && tab === 'pending' && count.managedEnabled.value" :managed="count.managedEnabled.value" />
    <Modal v-if="companyOverview" :title="t('flow_inbox.companies.title')" width-class="max-w-xl" @close="companyOverview = false">
      <ApprovalCompanyOverview @close="companyOverview = false" />
    </Modal>
    <Modal v-if="otherWork" :title="t('flow_inbox.other_work.title')" width-class="max-w-2xl" @close="otherWork = false">
      <ApprovalOtherWork />
    </Modal>

    <!-- Zamítnutí: důvod je povinný -->
    <Modal v-if="rejectTarget" :title="t(reasonAction === 'return' ? 'purchase_approval.workflow.return' : 'purchase_approval.reject_dialog.title')" width-class="max-w-lg" @close="rejectTarget = null">
      <div class="space-y-3" data-test="approval-reject-dialog">
        <p class="text-sm text-neutral-600">
          {{ t('purchase_approval.reject_dialog.intro', { number: rejectTarget.invoice.document_number || `#${rejectTarget.purchase_invoice_id}`, supplier: rejectTarget.invoice.supplier_name || '' }) }}
        </p>
        <div>
          <label for="approval-reject-reason" class="block text-sm font-medium text-neutral-700 mb-1">{{ t(reasonAction === 'return' ? 'purchase_approval.workflow.return_reason' : 'purchase_approval.reject_dialog.reason') }} *</label>
          <textarea id="approval-reject-reason" v-model="rejectReason" rows="4" maxlength="500"
            :placeholder="t('purchase_approval.reject_dialog.reason_placeholder')"
            class="w-full px-3 py-2 border border-neutral-300 rounded-md text-sm" data-test="approval-reject-reason"></textarea>
        </div>
        <p v-if="rejectError" class="rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 text-sm text-danger-500">{{ rejectError }}</p>
      </div>
      <template #footer>
        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" :class="btnOutline('neutral')" @click="rejectTarget = null">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
            {{ t('common.cancel') }}
          </button>
          <button type="button" :disabled="busyId !== null" :class="btnFilled(reasonAction === 'return' ? 'warning' : 'danger')" data-test="approval-reject-confirm" @click="confirmReject">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="reasonAction === 'return' ? ICONS.uturn : ICONS.x" /></svg>
            {{ t(reasonAction === 'return' ? 'purchase_approval.workflow.return' : 'purchase_approval.reject_dialog.confirm') }}
          </button>
        </div>
      </template>
    </Modal>
  </div>
</template>
