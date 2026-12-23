<script setup lang="ts">
import { onActivated, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { procurementApi, type ProcurementDecision, type ProcurementDocument, type ProcurementTask } from '@/api/procurement'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { useDemoMode } from '@/composables/useDemoMode'
import { useToast } from '@/composables/useToast'
import { useSupplierStore } from '@/stores/supplier'
import { fieldClass, labelClass } from '@/pages/procurement/procurementModel'
import EmptyState from '@/components/ui/EmptyState.vue'
import Modal from '@/components/ui/Modal.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import { btnFilled, btnOutline, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import ProcurementDocumentContent from './ProcurementDocumentContent.vue'

const emit = defineEmits<{ decided: [] }>()
const { t } = useI18n()
const supplier = useSupplierStore()
const toast = useToast()
const { blockDemoMutation } = useDemoMode()
const tasks = ref<ProcurementTask[]>([])
const page = ref(1)
const total = ref(0)
const pageSize = 10
const loading = ref(false)
const failed = ref(false)
const task = ref<ProcurementTask | null>(null)
const document = ref<ProcurementDocument | null>(null)
const busy = ref(false)
const opening = ref(false)
const error = ref('')
const comment = ref('')
let listVersion = 0
let detailVersion = 0

async function load() {
  const request = ++listVersion
  const offset = (page.value - 1) * pageSize
  loading.value = true
  failed.value = false
  try {
    const response = await procurementApi.tasks({ offset, limit: pageSize + 1 })
    if (request !== listVersion) return
    if (!response.data.length && page.value > 1) {
      page.value--
      return
    }
    tasks.value = response.data.slice(0, pageSize)
    total.value = response.total ?? offset + response.data.length
  } catch {
    if (request === listVersion) failed.value = true
  } finally {
    if (request === listVersion) loading.value = false
  }
}

async function open(target: ProcurementTask) {
  const request = ++detailVersion
  task.value = target
  document.value = null
  comment.value = ''
  error.value = ''
  opening.value = true
  try {
    const current = await procurementApi.document(target.document_id)
    if (request !== detailVersion) return
    if (current.revision !== target.revision || current.status !== 'pending') {
      error.value = t('procurement.tasks.changed')
      return
    }
    document.value = current
  } catch (reason) {
    if (request === detailVersion) error.value = apiErrorMessage(reason, t('errors.generic'))
  } finally {
    if (request === detailVersion) opening.value = false
  }
}

function close() {
  detailVersion++
  task.value = null
  document.value = null
  comment.value = ''
  opening.value = false
  busy.value = false
}

async function decide(decision: ProcurementDecision) {
  const current = task.value
  if (!current || !document.value || busy.value || blockDemoMutation()) return
  const reason = comment.value.trim()
  if (decision !== 'approve' && !reason) {
    error.value = t('procurement.action.reason_required')
    return
  }
  const request = detailVersion
  busy.value = true
  error.value = ''
  try {
    await procurementApi.decide(current.document_id, { revision: current.revision, task_id: current.id, decision, comment: reason || undefined })
    if (request !== detailVersion) return
    close()
    emit('decided')
    toast.success(t('procurement.tasks.decided'))
    await load()
  } catch (reason) {
    if (request !== detailVersion) return
    const code = apiErrorCode(reason)
    if (code === 'approval_document_changed' || code === 'approval_already_decided') {
      document.value = null
      error.value = t('procurement.tasks.changed')
      await load()
    } else error.value = apiErrorMessage(reason, t('errors.generic'))
  } finally {
    if (request === detailVersion) busy.value = false
  }
}

watch(() => supplier.currentSupplierId, () => {
  close()
  tasks.value = []
  total.value = 0
  if (page.value !== 1) page.value = 1
  else void load()
}, { immediate: true })
watch(page, load)
onActivated(() => {
  if (!loading.value && !task.value) void load()
})
</script>

<template>
  <section class="mb-4 space-y-3 rounded-lg border border-neutral-200 bg-surface p-4" data-test="procurement-tasks">
    <h2 class="text-lg font-semibold">{{ t('procurement.tasks.title') }}</h2>
    <p v-if="loading" role="status" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <EmptyState v-else-if="failed" variant="failed" @action="load" />
    <p v-else-if="!tasks.length" class="text-sm text-neutral-600">{{ t('procurement.tasks.empty') }}</p>
    <template v-else>
      <ul class="divide-y divide-neutral-200">
        <li v-for="row in tasks" :key="row.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
          <div class="min-w-0">
            <div class="flex flex-wrap gap-x-2 gap-y-1 text-xs text-neutral-600">
              <span>{{ t(`procurement.kind.${row.document_kind}`) }} · {{ row.number }}</span>
              <span>{{ t('procurement.revision', { n: row.revision }) }}</span>
              <span v-if="row.requested_at">{{ formatDate(row.requested_at) }}</span>
            </div>
            <p class="break-words text-sm font-medium">{{ row.title }}</p>
            <div class="text-sm text-neutral-600">
              {{ row.name }} · {{ t('purchase_approval.workflow.step_number', { n: row.stage + 1 }) }}
              <template v-if="row.amount_czk !== null"> · {{ formatMoney(row.amount_czk) }}</template>
            </div>
          </div>
          <button type="button" :class="btnOutlineSm('primary')" @click="open(row)">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.eye" /></svg>
            {{ t('procurement.tasks.review') }}
          </button>
        </li>
      </ul>
      <PaginationBar v-model:page="page" :per-page="pageSize" :total="total" embedded />
    </template>
    <Modal v-if="task" :title="task.number + ' · ' + task.title" width-class="max-w-5xl" :dirty="!!comment" @close="!busy && close()">
      <div class="space-y-3">
        <p v-if="opening" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
        <template v-if="document">
          <p class="text-sm font-medium">{{ task.name }} · {{ t('procurement.revision', { n: task.revision }) }}</p>
          <ProcurementDocumentContent :document="document" :lines="document.lines" />
          <label :class="labelClass">
            {{ t('procurement.tasks.comment') }}
            <textarea v-model.trim="comment" rows="2" maxlength="500" :class="fieldClass" />
          </label>
          <div class="flex flex-wrap gap-2">
            <button type="button" :disabled="busy" :class="btnFilled('success')" @click="decide('approve')">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
              {{ t('procurement.decision.approve') }}
            </button>
            <button type="button" :disabled="busy" :class="btnOutline('warning')" @click="decide('return')">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.uturn" /></svg>
              {{ t('procurement.decision.return') }}
            </button>
            <button type="button" :disabled="busy" :class="btnOutline('danger')" @click="decide('reject')">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
              {{ t('procurement.decision.reject') }}
            </button>
          </div>
        </template>
        <p v-if="error" role="alert" class="rounded bg-danger-50 p-2 text-sm text-danger-700">{{ error }}</p>
      </div>
    </Modal>
  </section>
</template>
