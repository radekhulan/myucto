<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import {
  approvalErrorMessage, purchaseApprovalsApi,
  type PurchaseApprovalDiscussionChange, type PurchaseApprovalDiscussionResult,
} from '@/api/purchaseApprovals'
import { documentRequestsApi, type DocumentRequest } from '@/api/documentRequests'
import { ICONS, btnFilledSm, btnOutlineSm } from '@/components/ui/buttonStyles'
import { formInput, formLabel, formTextarea } from '@/components/ui/formStyles'
import { formatDate } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'

const props = defineProps<{ invoiceId: number }>()
const { t } = useI18n()
const toast = useToast()
const result = ref<PurchaseApprovalDiscussionResult | null>(null)
const loading = ref(false)
const failed = ref(false)
const sending = ref(false)
const ask = ref(false)
const question = ref('')
const assignee = ref<number | ''>('')
const answerFor = ref<number | null>(null)
const answer = ref('')
const clientSelection = ref(false)
const clientLoading = ref(false)
const clientError = ref('')
const clientRequestId = ref<number | ''>('')
const clientCandidates = ref<DocumentRequest[]>([])
let generation = 0

async function load(before?: number): Promise<void> {
  const started = ++generation
  failed.value = false
  loading.value = true
  try {
    const next = await purchaseApprovalsApi.discussion(props.invoiceId, before)
    if (started === generation) {
      result.value = before && result.value ? { ...next, data: [...result.value.data, ...next.data] } : next
    }
  } catch {
    if (started === generation) failed.value = true
  } finally {
    if (started === generation) loading.value = false
  }
}

function resetForm(): void {
  ask.value = false
  question.value = ''
  assignee.value = ''
  answerFor.value = null
  answer.value = ''
}

watch(() => props.invoiceId, () => {
  result.value = null
  clientSelection.value = false
  clientRequestId.value = ''
  clientCandidates.value = []
  resetForm()
  void load()
}, { immediate: true })

async function save(change: PurchaseApprovalDiscussionChange): Promise<void> {
  if (sending.value) return
  const started = ++generation
  sending.value = true
  try {
    const updated = await purchaseApprovalsApi.changeDiscussion(props.invoiceId, change)
    if (started === generation) {
      result.value = updated
      resetForm()
      if (change.action === 'link_client_request') {
        clientSelection.value = false
        clientRequestId.value = ''
      }
    }
  } catch (error) {
    if (started === generation) toast.error(approvalErrorMessage(error, t))
  } finally {
    sending.value = false
  }
}

async function openClientSelection(): Promise<void> {
  const invoiceId = props.invoiceId
  clientSelection.value = true
  clientLoading.value = true
  clientError.value = ''
  try {
    const linked = new Set((result.value?.client_requests ?? []).map(item => item.id))
    const candidates = await documentRequestsApi.list(['requested', 'uploaded'])
    if (invoiceId === props.invoiceId) clientCandidates.value = candidates.filter(item => !linked.has(item.id))
  } catch (error) {
    if (invoiceId === props.invoiceId) clientError.value = approvalErrorMessage(error, t)
  } finally {
    if (invoiceId === props.invoiceId) clientLoading.value = false
  }
}

function startAnswer(id: number): void {
  resetForm()
  answerFor.value = id
}
</script>

<template>
  <section id="workflow-discussion" class="space-y-3" data-test="workflow-discussion">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="font-semibold">{{ t('flow_inbox.discussion.title') }}</h2>
      <button v-if="result?.can_ask && !ask" type="button" :class="btnOutlineSm('primary')" data-test="discussion-ask"
        @click="resetForm(); ask = true">
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
        {{ t('flow_inbox.discussion.ask') }}
      </button>
    </div>

    <p v-if="loading && !result" class="text-sm text-neutral-500" aria-live="polite">{{ t('common.loading') }}</p>
    <div v-if="failed" class="flex flex-wrap items-center gap-2">
      <p class="text-sm text-danger-700" role="status">{{ t('flow_inbox.discussion.load_error') }}</p>
      <button type="button" :class="btnOutlineSm('neutral')" @click="load()">{{ t('flow_inbox.discussion.retry') }}</button>
    </div>
    <p v-else-if="result && !result.data.length && !ask" class="text-sm text-neutral-500">{{ t('flow_inbox.discussion.empty') }}</p>

    <form v-if="ask" class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-3" data-test="discussion-ask-form"
      @submit.prevent="save({ action: 'ask', message: question, assignee_id: assignee || undefined })">
      <label v-if="result?.assignees.length" :class="formLabel">
        {{ t('flow_inbox.discussion.recipient') }}
        <select v-model.number="assignee" :class="formInput">
          <option value="">{{ t('flow_inbox.discussion.accounting') }}</option>
          <option v-for="person in result.assignees" :key="person.id" :value="person.id">{{ person.name }}</option>
        </select>
      </label>
      <p v-else class="text-sm text-neutral-600">{{ t('flow_inbox.discussion.to', { name: t('flow_inbox.discussion.accounting') }) }}</p>
      <label :class="formLabel">
        {{ t('flow_inbox.discussion.question') }}
        <textarea v-model="question" :class="formTextarea" rows="3" maxlength="2000" required data-test="discussion-question" />
      </label>
      <div class="flex flex-wrap gap-2">
        <button type="submit" :disabled="sending || !question.trim()" :class="btnFilledSm('primary')">{{ t('flow_inbox.discussion.send') }}</button>
        <button type="button" :class="btnOutlineSm('neutral')" @click="resetForm">{{ t('common.cancel') }}</button>
      </div>
    </form>

    <ul v-if="result?.data.length" class="space-y-2">
      <li v-for="item in result.data" :key="item.id" class="space-y-2 rounded-lg border border-neutral-200 bg-surface p-3">
        <div class="flex flex-wrap justify-between gap-1 text-xs text-neutral-500">
          <span>
            {{ item.asked_by || t('flow_inbox.discussion.unavailable') }}
            · {{ t('flow_inbox.discussion.to', { name: item.assigned_to || t(item.target_accounting ? 'flow_inbox.discussion.accounting' : 'flow_inbox.discussion.unavailable') }) }}
            · {{ formatDate(item.asked_at) }}
          </span>
          <span>{{ t(item.resolved_at ? 'flow_inbox.discussion.resolved' : item.answered_at ? 'flow_inbox.discussion.answered' : 'flow_inbox.discussion.open') }}</span>
        </div>
        <p class="whitespace-pre-wrap break-words text-sm">{{ item.question }}</p>
        <div v-if="item.answer" class="space-y-1 rounded bg-neutral-50 p-2 text-sm">
          <p class="text-xs text-neutral-500">{{ item.answered_by }} · {{ formatDate(item.answered_at) }}</p>
          <p class="whitespace-pre-wrap break-words">{{ item.answer }}</p>
        </div>
        <form v-if="answerFor === item.id" class="space-y-2" @submit.prevent="save({ action: 'answer', discussion_id: item.id, message: answer })">
          <label :class="formLabel">
            {{ t('flow_inbox.discussion.answer') }}
            <textarea v-model="answer" :class="formTextarea" rows="3" maxlength="2000" required />
          </label>
          <div class="flex flex-wrap gap-2">
            <button type="submit" :disabled="sending || !answer.trim()" :class="btnFilledSm('primary')">{{ t('flow_inbox.discussion.send') }}</button>
            <button type="button" :class="btnOutlineSm('neutral')" @click="resetForm">{{ t('common.cancel') }}</button>
          </div>
        </form>
        <div v-else class="flex flex-wrap gap-2">
          <button v-if="item.can_answer" type="button" :disabled="sending" :class="btnOutlineSm('primary')" data-test="discussion-answer"
            @click="startAnswer(item.id)">{{ t('flow_inbox.discussion.reply') }}</button>
          <button v-if="item.can_resolve" type="button" :disabled="sending" :class="btnOutlineSm('success')" data-test="discussion-resolve"
            @click="save({ action: 'resolve', discussion_id: item.id })">{{ t('flow_inbox.discussion.resolve') }}</button>
        </div>
      </li>
    </ul>
    <button v-if="result?.next_before" type="button" :disabled="loading" :class="btnOutlineSm('neutral')" @click="load(result.next_before)">
      {{ t('flow_inbox.discussion.older') }}
    </button>
    <div v-if="result && (result.can_link_client_requests || result.client_requests?.length)" class="space-y-2 border-t border-neutral-200 pt-3">
      <h3 class="font-semibold">{{ t('flow_inbox.client_requests.title') }}</h3>
      <ul v-if="result.client_requests?.length" class="space-y-2">
        <li v-for="item in result.client_requests" :key="item.id" class="flex flex-wrap items-baseline justify-between gap-2 text-sm">
          <div>
            <RouterLink :to="{ name: 'document-requests', hash: `#document-request-${item.id}` }" class="text-primary-700 hover:underline">{{ item.description }}</RouterLink>
            <span class="ml-2 text-xs text-neutral-500">{{ t(`document_requests.status_${item.status}`) }}</span>
          </div>
          <button v-if="result.can_link_client_requests" type="button" :disabled="sending" :class="btnOutlineSm('neutral')"
            @click="save({ action: 'unlink_client_request', document_request_id: item.id })">{{ t('flow_inbox.client_requests.unlink') }}</button>
        </li>
      </ul>
      <div v-if="result.can_link_client_requests" class="flex flex-wrap gap-2">
        <button v-if="!clientSelection" type="button" :class="btnOutlineSm('primary')"
          data-test="discussion-link-client-request" @click="openClientSelection">{{ t('flow_inbox.client_requests.pick') }}</button>
        <RouterLink :to="{ name: 'document-requests' }" :class="btnOutlineSm('neutral')">{{ t('flow_inbox.client_requests.open') }}</RouterLink>
      </div>
      <form v-if="clientSelection" class="space-y-2" data-test="discussion-link-client-form"
        @submit.prevent="clientRequestId && save({ action: 'link_client_request', document_request_id: clientRequestId })">
        <p v-if="clientLoading" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
        <p v-else-if="clientError" role="alert" class="text-sm text-danger-700">{{ clientError }}</p>
        <p v-else-if="!clientCandidates.length" class="text-sm text-neutral-600">{{ t('flow_inbox.client_requests.empty') }}</p>
        <label v-else :class="formLabel">
          {{ t('flow_inbox.client_requests.recipient') }}
          <select v-model.number="clientRequestId" :class="formInput" data-test="discussion-client-request">
            <option value="">{{ t('flow_inbox.client_requests.pick') }}</option>
            <option v-for="candidate in clientCandidates" :key="candidate.id" :value="candidate.id">{{ candidate.description }}</option>
          </select>
        </label>
        <div class="flex flex-wrap gap-2">
          <button type="submit" :class="btnFilledSm('primary')" :disabled="!clientRequestId || sending">{{ t('flow_inbox.client_requests.link') }}</button>
          <button type="button" :class="btnOutlineSm('neutral')" @click="clientSelection = false; clientRequestId = ''">{{ t('common.cancel') }}</button>
        </div>
      </form>
    </div>
  </section>
</template>
