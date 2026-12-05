<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { isAxiosError } from 'axios'
import {
  companyMessageFilters, companyMessageStatuses, companyMessagesApi, companyMessagesPath,
  type CompanyMessage, type CompanyMessageAssignee, type CompanyMessageFilter, type CompanyMessageList,
  type CompanyMessageStatus, type CompanyMessageTopic, type CompanyMessageWorkflowUpdate,
} from '@/api/companyMessages'
import { messageContextFromQuery, type CompanyMessageContext as MessageContext } from '@/api/companyMessageContext'
import CompanyMessageContext from '@/components/documents/CompanyMessageContext.vue'
import CompanyMessageCalendar from '@/components/documents/CompanyMessageCalendar.vue'
import CompanyMessageIntakeButton from '@/components/documents/CompanyMessageIntakeButton.vue'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import DateInput from '@/components/ui/DateInput.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formatDate, formatDateTime } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { downloadApiFile } from '@/utils/downloadFile'
import { usePaneActivity } from '@/workspace/paneActivity'

const { t } = useI18n()
const router = useRouter()
const route = useRoute()
const auth = useAuthStore()
const supplier = useSupplierStore()
const toast = useToast()
const paneActive = usePaneActivity()

const canWrite = computed(() => auth.canWrite('documents.messages'))
const canDelete = computed(() => auth.canWrite('documents.messages.delete'))
const staff = computed(() => !auth.isClientRole)
const canManage = computed(() => staff.value && canWrite.value)
const availableFilters = computed<readonly CompanyMessageFilter[]>(() => staff.value
  ? companyMessageFilters
  : [...companyMessageStatuses, 'overdue', 'action_required'])
const view = computed<CompanyMessageList>(() => {
  if (route.query.archived === '1') return 'archived'
  return route.query.unread === '1' ? 'unread' : 'active'
})
const workflowFilter = computed(() => availableFilters.value.find(filter => filter === route.query.workflow))
const search = computed(() => typeof route.query.search === 'string' ? route.query.search.trim() : '')
const selectedId = computed(() => {
  const value = typeof route.query.topic === 'string' ? Number(route.query.topic) : 0
  return Number.isSafeInteger(value) && value > 0 ? value : null
})
const pendingContext = computed(() => selectedId.value === null
  ? messageContextFromQuery(route.query.context_type, route.query.context_id)
  : null)
const requestReply = computed(() => canManage.value && route.query.request_reply === '1')
const openLatestOnEntry = computed(() => Object.keys(route.query).length === 0)
const creating = ref(false)
const topics = ref<CompanyMessageTopic[]>([])
const topicBefore = ref<number | null>(null)
const loadingTopics = ref(false)
const calendarRefresh = ref(0)
const topicError = ref(false)
const conversation = ref<Awaited<ReturnType<typeof companyMessagesApi.get>> | null>(null)
const loadingConversation = ref(false)
const conversationError = ref('')
const confirmingDelete = ref(false)
const updatingTopic = ref(false)
const editingWorkflow = ref(false)
const assignees = ref<CompanyMessageAssignee[]>([])
const loadingAssignees = ref(false)
const assigneesError = ref(false)
const workflowFields = ref<{ state: CompanyMessageStatus; assignee: number | null; due: string; notifyByEmail: boolean }>({
  state: 'open', assignee: null, due: '', notifyByEmail: true,
})
const originalWorkflow = ref<(typeof workflowFields.value & { version: number }) | null>(null)
const scrollArea = ref<HTMLElement | null>(null)
const sending = ref(false)
const title = ref('')
const publicBody = ref('')
const internalBody = ref('')
const expectsReply = ref(false)
const notifyByEmail = ref(true)
const dueOn = ref('')
const dueInputId = useId()
const internalNote = ref(false)
const body = computed({
  get: () => internalNote.value ? internalBody.value : publicBody.value,
  set: (value: string) => {
    if (internalNote.value) internalBody.value = value
    else publicBody.value = value
  },
})
const searchInput = ref('')
const file = ref<File | null>(null)
const fileInput = ref<HTMLInputElement | null>(null)
let listRevision = 0
let conversationRevision = 0
let latestMarked = 0
let timer: number | undefined

const actions = computed<ActionItem[]>(() => [
  { key: 'create', label: t('company_messages.create'), icon: 'plus', tier: 'primary', variant: 'primary',
    show: canWrite.value && !creating.value, disabled: sending.value || updatingTopic.value, run: startCreate },
])
const topicActions = computed<ActionItem[]>(() => [
  { key: 'resolve', label: t(conversation.value?.workflow_status === 'resolved' ? 'company_messages.reopen' : 'company_messages.resolve'),
    icon: conversation.value?.workflow_status === 'resolved' ? 'uturn' : 'check', tier: 'primary',
    variant: conversation.value?.workflow_status === 'resolved' ? 'neutral' : 'success',
    show: canManage.value && !conversation.value?.is_archived, disabled: sending.value || updatingTopic.value || editingWorkflow.value,
    run: toggleResolved },
  { key: 'workflow', label: t('company_messages.edit_workflow'), icon: 'edit', tier: 'secondary', variant: 'neutral',
    show: canManage.value && !conversation.value?.is_archived && !editingWorkflow.value,
    disabled: sending.value || updatingTopic.value, run: startWorkflowEdit },
  { key: 'archive', label: t(conversation.value?.is_archived ? 'company_messages.restore_topic' : 'company_messages.archive_topic'),
    icon: 'archive', tier: conversation.value?.is_archived || !canManage.value ? 'primary' : 'secondary', variant: 'neutral', show: canWrite.value,
    disabled: sending.value || updatingTopic.value, run: () => changeTopic(false) },
  { key: 'delete', label: t('company_messages.delete_topic'), icon: 'trash', tier: 'secondary', variant: 'danger',
    show: canDelete.value, disabled: sending.value || updatingTopic.value, run: () => { confirmingDelete.value = true } },
])
const canSend = computed(() => canWrite.value && !sending.value && !updatingTopic.value && !editingWorkflow.value && (creating.value
  ? !!title.value.trim() && !!body.value.trim()
  : !!conversation.value && !conversation.value.is_archived && (!!body.value.trim() || (!internalNote.value && !!file.value))))

function errorText(error: unknown): string {
  return isAxiosError(error) ? error.response?.data?.error?.message || t('common.error') : t('common.error')
}

function topicRoute(id: number | null, list = view.value, filter: CompanyMessageFilter | null | undefined = workflowFilter.value, text = search.value) {
  return {
    path: companyMessagesPath,
    query: {
      unread: list === 'unread' ? '1' : undefined, archived: list === 'archived' ? '1' : undefined,
      workflow: filter ?? undefined, search: text || undefined, topic: id ?? undefined,
      list: id === null && list === 'active' && !filter && !text ? '1' : undefined,
    },
  }
}

function clearDraft() {
  title.value = ''
  publicBody.value = ''
  internalBody.value = ''
  expectsReply.value = false
  notifyByEmail.value = true
  dueOn.value = ''
  internalNote.value = false
  removeFile()
}

function nameInvoiceTopic(context: MessageContext) {
  if (!creating.value || !context.invoice || pendingContext.value?.kind !== context.kind
    || pendingContext.value.target_id !== context.target_id || sending.value) return
  const key = `company_message_context.target.${context.kind}`
  if (title.value !== t(key, { id: context.target_id })) return
  const number = context.invoice.number || context.invoice.vendor_number
  title.value = number ? t(key, { id: number }) : t(`company_message_context.${context.kind}`)
}

function startCreate() {
  clearDraft()
  creating.value = true
}

function cancelCreate(clearContext = true) {
  creating.value = false
  clearDraft()
  if (clearContext && pendingContext.value) void router.replace(topicRoute(null))
}

function openTopic(event: MouseEvent) {
  if (sending.value || updatingTopic.value) event.preventDefault()
  else if (creating.value) cancelCreate(false)
}

function removeFile() {
  file.value = null
  if (fileInput.value) fileInput.value.value = ''
}

function chooseFile(event: Event) {
  const input = event.target as HTMLInputElement
  const chosen = input.files?.[0]
  if (!chosen) return
  if (chosen.size > 10 * 1024 * 1024) {
    removeFile()
    toast.error(t('company_messages.file_size'))
    return
  }
  file.value = chosen
}

async function loadTopics(before?: number, silent = false) {
  const revision = ++listRevision
  if (!silent) loadingTopics.value = true
  try {
    const result = await companyMessagesApi.list(view.value, before, workflowFilter.value, search.value || undefined)
    if (revision !== listRevision) return
    if (before) {
      const shown = new Set(topics.value.map(topic => topic.id))
      topics.value.push(...result.items.filter(topic => !shown.has(topic.id)))
      topicBefore.value = result.next_before
    } else {
      topics.value = result.items
      topicBefore.value = result.next_before
      ++calendarRefresh.value
    }
    topicError.value = false
  } catch {
    if (revision === listRevision && !silent) topicError.value = true
  } finally {
    if (revision === listRevision) loadingTopics.value = false
  }
}

async function loadConversation(before?: number, silent = false) {
  const id = selectedId.value
  if (!id) return
  const revision = ++conversationRevision
  if (!silent) loadingConversation.value = true
  try {
    const result = await companyMessagesApi.get(id, before)
    if (revision !== conversationRevision) return
    if (before && conversation.value) {
      const area = scrollArea.value
      const previousHeight = area?.scrollHeight ?? 0
      conversation.value.is_archived = result.is_archived
      conversation.value.messages.unshift(...result.messages)
      conversation.value.next_before = result.next_before
      await nextTick()
      if (area) area.scrollTop += area.scrollHeight - previousHeight
      return
    }

    const previous = conversation.value
    const firstNewPageId = result.messages[0]?.id ?? 0
    if (previous?.id === id && (previous.messages.at(-1)?.id ?? 0) >= firstNewPageId) {
      const older = previous.messages.filter(message => message.id < firstNewPageId)
      if (older.length) {
        result.messages.unshift(...older)
        result.next_before = previous.next_before
      }
    }
    const last = result.messages.at(-1)?.id ?? 0
    const lastPublic = result.messages.filter(message => !message.is_internal).at(-1)?.id ?? 0
    const changed = last !== previous?.messages.at(-1)?.id
    conversation.value = result
    conversationError.value = ''
    await nextTick()
    if (revision !== conversationRevision) return
    if (changed && scrollArea.value) scrollArea.value.scrollTop = scrollArea.value.scrollHeight
    if (!result.is_archived && lastPublic > latestMarked && paneActive.value && !document.hidden && !creating.value) {
      await companyMessagesApi.markRead(id, lastPublic)
      if (revision !== conversationRevision) return
      latestMarked = lastPublic
      if (view.value === 'unread') topics.value = topics.value.filter(topic => topic.id !== id || topic.last_message_id > lastPublic)
      else topics.value.forEach(topic => {
        if (topic.id === id && topic.last_message_id <= lastPublic) topic.unread = false
      })
    }
  } catch (error) {
    if (revision !== conversationRevision) return
    if (isAxiosError(error) && error.response?.status === 404) {
      conversation.value = null
      confirmingDelete.value = false
      conversationError.value = t('company_messages.topic_missing')
    } else if (!silent && !conversation.value) {
      conversationError.value = errorText(error)
    }
  } finally {
    if (revision === conversationRevision) loadingConversation.value = false
  }
}

async function submit() {
  if (!canSend.value) return
  const companyId = supplier.currentSupplierId
  const newTopic = creating.value
  const previousSelection = selectedId.value
  const id = newTopic ? null : previousSelection
  const context = newTopic ? pendingContext.value : null
  const isNote = internalNote.value
  sending.value = true
  try {
    const result = await companyMessagesApi.send(id, title.value.trim(), body.value.trim(), isNote ? null : file.value, {
      expectsReply: !isNote && expectsReply.value, internal: isNote, context,
      ...(newTopic && canManage.value ? { notifyByEmail: notifyByEmail.value, dueOn: dueOn.value } : {}),
    })
    if (supplier.currentSupplierId !== companyId || selectedId.value !== previousSelection || creating.value !== newTopic) return
    if (newTopic && pendingContext.value !== context) return
    if (isNote) {
      internalBody.value = ''
      internalNote.value = false
    } else {
      publicBody.value = ''
      title.value = ''
      expectsReply.value = false
      removeFile()
    }
    creating.value = false
    if (id === null) await router.push({ path: companyMessagesPath, query: { topic: result.topic_id } })
    else if (id === selectedId.value) {
      if (!isNote && requestReply.value) await router.replace(topicRoute(id))
      await loadConversation()
    }
    await loadTopics()
  } catch (error) {
    if (companyId === supplier.currentSupplierId) {
      toast.error(errorText(error))
      if (id !== null && id === selectedId.value && isAxiosError(error) && error.response?.status === 409) {
        await loadConversation()
      }
    }
  } finally {
    sending.value = false
  }
}

function startWorkflowEdit() {
  const topic = conversation.value
  if (!topic?.workflow_version || !canManage.value || topic.is_archived) return
  const fields = {
    state: topic.workflow_status, assignee: topic.assignee_user_id ?? null, due: topic.due_on ?? '',
    notifyByEmail: topic.notify_by_email ?? true,
  }
  originalWorkflow.value = { ...fields, version: topic.workflow_version }
  workflowFields.value = { ...fields }
  editingWorkflow.value = true
  void loadAssignees()
}

async function loadAssignees() {
  const companyId = supplier.currentSupplierId
  const topicId = selectedId.value
  loadingAssignees.value = true
  assigneesError.value = false
  assignees.value = []
  try {
    const items = await companyMessagesApi.assignees()
    if (supplier.currentSupplierId === companyId && selectedId.value === topicId) assignees.value = items
  } catch {
    if (supplier.currentSupplierId === companyId && selectedId.value === topicId) assigneesError.value = true
  } finally {
    if (supplier.currentSupplierId === companyId && selectedId.value === topicId) loadingAssignees.value = false
  }
}

function closeWorkflowEdit() {
  editingWorkflow.value = false
  originalWorkflow.value = null
}

async function updateWorkflow(patch: CompanyMessageWorkflowUpdate) {
  const topic = conversation.value
  if (!topic || topic.is_archived || updatingTopic.value || sending.value || !canManage.value) return
  const companyId = supplier.currentSupplierId
  updatingTopic.value = true
  try {
    await companyMessagesApi.updateWorkflow(topic.id, patch)
    if (supplier.currentSupplierId !== companyId || selectedId.value !== topic.id) return
    closeWorkflowEdit()
    await Promise.all([loadTopics(), loadConversation()])
  } catch (error) {
    if (supplier.currentSupplierId !== companyId || selectedId.value !== topic.id) return
    toast.error(errorText(error))
    if (isAxiosError(error) && [404, 409].includes(error.response?.status ?? 0)) {
      closeWorkflowEdit()
      await Promise.all([loadTopics(), loadConversation()])
    }
  } finally {
    updatingTopic.value = false
  }
}

function toggleResolved() {
  const topic = conversation.value
  if (topic?.workflow_version) {
    void updateWorkflow({
      workflow_version: topic.workflow_version,
      workflow_status: topic.workflow_status === 'resolved' ? 'waiting_accountant' : 'resolved',
    })
  }
}

function submitWorkflow() {
  const previous = originalWorkflow.value
  if (!previous) return
  const { state, assignee, due, notifyByEmail } = workflowFields.value
  const patch: CompanyMessageWorkflowUpdate = { workflow_version: previous.version }
  if (state !== previous.state) patch.workflow_status = state
  if (assignee !== previous.assignee) patch.assignee_user_id = assignee
  if (due !== previous.due) patch.due_on = due || null
  if (notifyByEmail !== previous.notifyByEmail) patch.notify_by_email = notifyByEmail
  if (Object.keys(patch).length > 1) void updateWorkflow(patch)
  else closeWorkflowEdit()
}

function statusStyle(state: CompanyMessageStatus) {
  if (state === 'resolved') return 'bg-success-100 text-success-800'
  if (state === 'waiting_accountant' || state === 'waiting_client') return 'bg-warning-100 text-warning-800'
  return 'bg-neutral-100 text-neutral-700'
}

function closeDelete() {
  if (!updatingTopic.value) confirmingDelete.value = false
}

async function changeTopic(remove: boolean) {
  const topic = conversation.value
  if (!topic || updatingTopic.value || sending.value || !(remove ? canDelete.value : canWrite.value)) return
  const companyId = supplier.currentSupplierId
  const archived = !topic.is_archived
  updatingTopic.value = true
  ++conversationRevision
  loadingConversation.value = false
  try {
    if (remove) await companyMessagesApi.remove(topic.id)
    else await companyMessagesApi.setArchived(topic.id, archived)

    if (companyId !== supplier.currentSupplierId || selectedId.value !== topic.id) return
    confirmingDelete.value = false
    closeWorkflowEdit()
    const nextView = remove ? view.value : archived ? 'archived' : 'active'
    const sameView = nextView === view.value
    if (!remove && conversation.value) conversation.value.is_archived = archived
    const destination = topicRoute(remove ? null : topic.id, nextView)
    await router.replace(!remove && !archived && requestReply.value
      ? { ...destination, query: { ...destination.query, request_reply: '1' } }
      : destination)
    if (sameView) await loadTopics()
    if (!remove && !archived) await loadConversation()
  } catch (error) {
    if (companyId === supplier.currentSupplierId && selectedId.value === topic.id) {
      toast.error(errorText(error))
      if (isAxiosError(error) && error.response?.status === 404) {
        await Promise.all([loadTopics(), loadConversation()])
      }
    }
  } finally {
    updatingTopic.value = false
  }
}

async function download(message: CompanyMessage) {
  if (!selectedId.value || !message.attachment_name) return
  try {
    await downloadApiFile(companyMessagesApi.attachmentPath(selectedId.value, message.id), message.attachment_name)
  } catch (error) {
    toast.error(errorText(error))
  }
}

function refreshVisible() {
  if (!paneActive.value || document.hidden || updatingTopic.value || !auth.canRead('documents.messages')) return
  if (!loadingTopics.value && topics.value.length <= 50) void loadTopics(undefined, true)
  else if (!loadingTopics.value) ++calendarRefresh.value
  const area = scrollArea.value
  if (!creating.value && !loadingConversation.value && conversation.value
      && area && area.scrollHeight - area.clientHeight - area.scrollTop < 32) {
    void loadConversation(undefined, true)
  }
}

watch(search, value => { searchInput.value = value }, { immediate: true })

watch([() => supplier.currentSupplierId, openLatestOnEntry, paneActive], async ([supplierId, autoOpen, active], _, onCleanup) => {
  if (!supplierId || !autoOpen || !active) return
  let cancelled = false
  onCleanup(() => { cancelled = true })
  try {
    const id = await companyMessagesApi.latestOpen()
    if (id && !cancelled && openLatestOnEntry.value && !creating.value) {
      await router.replace({ path: companyMessagesPath, query: { topic: id } })
    }
  } catch {
    // Při nedostupnosti výchozího tématu zůstane otevřený seznam témat.
  }
}, { immediate: true })

watch([view, workflowFilter, search, () => supplier.currentSupplierId], () => {
  topics.value = []
  topicBefore.value = null
  topicError.value = false
  void loadTopics()
}, { immediate: true })

watch([selectedId, pendingContext, () => supplier.currentSupplierId, canWrite], () => {
  ++conversationRevision
  conversation.value = null
  conversationError.value = ''
  confirmingDelete.value = false
  loadingConversation.value = false
  latestMarked = 0
  creating.value = canWrite.value && pendingContext.value !== null
  closeWorkflowEdit()
  clearDraft()
  if (creating.value && pendingContext.value) {
    const { kind, target_id } = pendingContext.value
    title.value = t(`company_message_context.target.${kind}`, { id: target_id })
  }
  expectsReply.value = requestReply.value
  if (selectedId.value) void loadConversation()
}, { immediate: true })

watch(requestReply, value => {
  if (value) {
    internalNote.value = false
    expectsReply.value = true
  }
})

watch(paneActive, active => {
  if (active) refreshVisible()
})
onMounted(() => {
  timer = window.setInterval(refreshVisible, 15000)
  document.addEventListener('visibilitychange', refreshVisible)
})
onBeforeUnmount(() => {
  ++listRevision
  ++conversationRevision
  window.clearInterval(timer)
  document.removeEventListener('visibilitychange', refreshVisible)
})
</script>

<template>
  <div class="space-y-4">
    <header class="flex flex-wrap items-start justify-between gap-2">
      <div>
        <h1 class="text-2xl font-semibold text-neutral-900">{{ t('company_messages.title') }}</h1>
        <p class="mt-1 max-w-prose text-sm text-neutral-600">{{ t('company_messages.intro') }}</p>
      </div>
      <ActionBar :actions="actions" />
    </header>

    <div class="grid items-start gap-4 lg:grid-cols-[minmax(15rem,1fr)_minmax(0,2fr)]">
      <div class="min-w-0 space-y-4" :class="selectedId || creating ? 'hidden lg:block' : ''">
        <CompanyMessageCalendar :supplier-id="supplier.currentSupplierId" :refresh-key="calendarRefresh"
          :disabled="sending || updatingTopic" @open-topic="openTopic" />
        <section
          class="min-w-0 overflow-hidden rounded-lg border border-neutral-200 bg-surface"
          :aria-label="t('company_messages.topics')"
        >
          <div class="space-y-2 border-b border-neutral-200 p-3 text-sm text-neutral-700">
            <label class="flex flex-wrap items-center gap-2">
              {{ t('company_messages.show_topics') }}
              <select :value="view" :disabled="sending || updatingTopic" class="min-w-0 flex-1 rounded-md border border-neutral-300 bg-surface px-2 py-1.5"
                @change="router.push(topicRoute(null, ($event.target as HTMLSelectElement).value as CompanyMessageList))">
                <option value="active">{{ t('company_messages.active_topics') }}</option>
                <option value="unread">{{ t('company_messages.unread_only') }}</option>
                <option value="archived">{{ t('company_messages.archived_topics') }}</option>
              </select>
            </label>
            <label class="flex flex-wrap items-center gap-2">
              {{ t('company_messages.workflow_filter') }}
              <select :value="workflowFilter ?? ''" :disabled="sending || updatingTopic"
                class="min-w-0 flex-1 rounded-md border border-neutral-300 bg-surface px-2 py-1.5"
                @change="router.push(topicRoute(null, view, availableFilters.find(filter => filter === ($event.target as HTMLSelectElement).value) ?? null))">
                <option value="">{{ t('company_messages.workflow_all') }}</option>
                <option v-for="filter in availableFilters" :key="filter" :value="filter">{{ t('company_messages.workflow_' + filter) }}</option>
              </select>
            </label>
            <form class="flex flex-wrap items-center gap-2" role="search" @submit.prevent="router.push(topicRoute(null, view, workflowFilter, searchInput.trim()))">
              <input v-model="searchInput" type="search" maxlength="180" :disabled="sending || updatingTopic"
                :aria-label="t('company_messages.search_topics')" :placeholder="t('company_messages.search_topics')"
                class="min-w-0 flex-1 rounded-md border border-neutral-300 bg-surface px-2 py-1.5" />
              <button type="submit" :class="btnOutline('neutral')" class="whitespace-nowrap" :disabled="sending || updatingTopic"
                :aria-label="t('company_messages.search_topics')" :title="t('company_messages.search_topics')">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path :d="ICONS.search" /></svg>
              </button>
            </form>
          </div>
          <div v-if="topicError" class="p-3 text-sm text-danger-700" role="alert">
            {{ t('common.error') }}
            <button type="button" class="ml-2 underline" @click="loadTopics()">{{ t('company_messages.retry') }}</button>
          </div>
          <p v-else-if="loadingTopics && !topics.length" class="p-4 text-sm text-neutral-500" role="status">{{ t('common.loading') }}</p>
          <p v-else-if="!topics.length" class="p-4 text-sm text-neutral-500">
            {{ t(workflowFilter || search ? 'company_messages.no_matching_topics'
              : view === 'unread' ? 'company_messages.no_unread' : view === 'archived' ? 'company_messages.no_archived' : 'company_messages.no_topics') }}
          </p>
          <ul v-if="topics.length" class="divide-y divide-neutral-100">
            <li v-for="topic in topics" :key="topic.id">
              <RouterLink :to="topicRoute(topic.id)" class="block px-3 py-2.5 hover:bg-neutral-50"
                :class="topic.id === selectedId && !creating ? 'bg-primary-50 text-primary-800' : 'text-neutral-800'"
                :aria-current="topic.id === selectedId && !creating ? 'true' : undefined"
                @click="openTopic">
                <span class="flex flex-wrap items-baseline justify-between gap-x-2 gap-y-1">
                  <span class="min-w-0 break-words text-sm" :class="topic.unread ? 'font-semibold' : 'font-medium'">{{ topic.title }}</span>
                  <span v-if="topic.unread" class="rounded-full bg-primary-100 px-2 py-0.5 text-xs font-medium text-primary-800">
                    {{ t('company_messages.unread') }}
                  </span>
                </span>
                <span class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-neutral-600">
                  <span class="rounded-full px-2 py-0.5 font-medium" :class="statusStyle(topic.workflow_status)">
                    {{ t('company_messages.workflow_' + topic.workflow_status) }}
                  </span>
                  <span v-if="topic.assignee_name" class="break-words">{{ topic.assignee_name }}</span>
                  <time v-if="topic.due_on" :datetime="topic.due_on" :class="topic.is_overdue ? 'font-medium text-danger-700' : ''">
                    {{ t(topic.is_overdue ? 'company_messages.show_overdue_on' : 'company_messages.show_due_on', { date: formatDate(topic.due_on) }) }}
                  </time>
                  <time :datetime="topic.last_activity_at">{{ formatDateTime(topic.last_activity_at) }}</time>
                </span>
              </RouterLink>
            </li>
          </ul>
          <button v-if="topicBefore" type="button" :class="btnOutline('neutral')" class="m-3" :disabled="loadingTopics"
            @click="loadTopics(topicBefore)">{{ t('company_messages.more_topics') }}</button>
        </section>
      </div>

      <section v-if="selectedId || creating" class="min-w-0 overflow-hidden rounded-lg border border-neutral-200 bg-surface">
        <header class="flex flex-wrap items-center justify-between gap-2 border-b border-neutral-200 px-4 py-3">
          <RouterLink v-if="!creating" :to="topicRoute(null)" class="inline-flex items-center gap-1 text-sm font-medium text-primary-700 lg:hidden">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
            {{ t('company_messages.topics') }}
          </RouterLink>
          <h2 class="w-full min-w-0 break-words text-lg font-semibold lg:w-auto">
            {{ creating ? t('company_messages.create') : conversation?.title }}
          </h2>
          <ActionBar v-if="!creating && conversation" :actions="topicActions" />
        </header>

        <div v-if="!creating && conversation" class="flex flex-wrap items-center gap-2 border-b border-neutral-200 px-4 py-2 text-sm text-neutral-700">
          <span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="statusStyle(conversation.workflow_status)">
            {{ t('company_messages.workflow_' + conversation.workflow_status) }}
          </span>
          <span v-if="staff">{{ conversation.assignee_name || t('company_messages.workflow_unassigned') }}</span>
          <time v-if="conversation.due_on" :datetime="conversation.due_on" :class="conversation.is_overdue ? 'font-medium text-danger-700' : ''">
            {{ t(conversation.is_overdue ? 'company_messages.show_overdue_on' : 'company_messages.show_due_on', { date: formatDate(conversation.due_on) }) }}
          </time>
        </div>
        <CompanyMessageContext v-if="!creating && conversation" :topic-id="conversation.id" class="mx-4 my-3" />
        <form v-if="!creating && editingWorkflow && conversation && !conversation.is_archived" class="space-y-3 border-b border-neutral-200 p-4"
          @submit.prevent="submitWorkflow">
          <div class="grid gap-3 sm:grid-cols-3">
            <label class="block min-w-0 text-sm font-medium">
              {{ t('company_messages.workflow_state') }}
              <select v-model="workflowFields.state" class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-2 py-2"
                :disabled="updatingTopic">
                <option v-for="status in companyMessageStatuses" :key="status" :value="status">{{ t('company_messages.workflow_' + status) }}</option>
              </select>
            </label>
            <label class="block min-w-0 text-sm font-medium">
              {{ t('company_messages.workflow_assignee') }}
              <select v-model="workflowFields.assignee" class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-2 py-2"
                :disabled="updatingTopic || loadingAssignees || assigneesError">
                <option :value="null">{{ t('company_messages.workflow_unassigned') }}</option>
                <option v-if="conversation.assignee_user_id && !assignees.some(user => user.id === conversation?.assignee_user_id)"
                  :value="conversation.assignee_user_id" disabled>{{ conversation.assignee_name }}</option>
                <option v-for="user in assignees" :key="user.id" :value="user.id">{{ user.name }}</option>
              </select>
            </label>
            <div class="min-w-0 text-sm font-medium">
              <label :for="dueInputId">{{ t('company_messages.optional_due_on') }}</label>
              <DateInput v-model="workflowFields.due" :input-id="dueInputId" min="1000-01-01" max="9999-12-31"
                :disabled="updatingTopic" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-2 py-2" />
            </div>
          </div>
          <label class="flex items-center gap-2 text-sm">
            <input v-model="workflowFields.notifyByEmail" type="checkbox" :disabled="updatingTopic"
              data-test="company-message-workflow-email" />
            {{ t('company_messages.notify_by_email') }}
          </label>
          <p v-if="assigneesError" class="text-sm text-danger-700" role="alert">
            {{ t('company_messages.assignees_error') }}
            <button type="button" class="ml-2 underline" @click="loadAssignees">{{ t('company_messages.retry') }}</button>
          </p>
          <div class="flex flex-wrap gap-2">
            <button type="submit" :class="btnFilled('primary')" class="whitespace-nowrap" :disabled="updatingTopic">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path :d="ICONS.check" /></svg>
              {{ t('common.save') }}
            </button>
            <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" :disabled="updatingTopic" @click="closeWorkflowEdit">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path :d="ICONS.x" /></svg>
              {{ t('common.cancel') }}
            </button>
          </div>
        </form>
        <p v-if="!creating && conversation?.is_archived" class="border-b border-neutral-200 bg-neutral-50 px-4 py-2 text-sm text-neutral-700">
          {{ t(canWrite ? 'company_messages.archived_reply_hint' : 'company_messages.archived_status') }}
        </p>
        <div v-if="!creating && conversationError" class="p-4 text-sm text-danger-700" role="alert">
          {{ conversationError }}
          <button type="button" class="ml-2 underline" @click="loadConversation()">{{ t('company_messages.retry') }}</button>
        </div>
        <p v-else-if="!creating && !conversation" class="p-4 text-sm text-neutral-500" role="status">{{ t('common.loading') }}</p>
        <div v-else-if="!creating && conversation" ref="scrollArea" class="max-h-[55vh] min-h-32 overflow-auto px-4 py-3">
          <div v-if="conversation.next_before" class="mb-3 text-center">
            <button type="button" :class="btnOutline('neutral')" :disabled="loadingConversation"
              @click="loadConversation(conversation.next_before)">{{ t('company_messages.more_messages') }}</button>
          </div>
          <ol class="space-y-3">
            <li v-for="message in conversation.messages" :key="message.id" class="flex"
              :class="message.author_id === auth.user?.id ? 'justify-end' : 'justify-start'">
              <article class="max-w-[95%] min-w-0 rounded-lg border px-3 py-2 sm:max-w-[85%]"
                :class="message.is_internal ? 'border-warning-200 bg-warning-50'
                  : message.author_id === auth.user?.id ? 'border-primary-100 bg-primary-50' : 'border-neutral-200 bg-neutral-50'">
                <header class="mb-1 flex flex-wrap items-baseline gap-x-2 text-xs text-neutral-600">
                  <strong v-if="message.is_internal" class="text-warning-800">{{ t('company_messages.internal_note') }}</strong>
                  <strong class="break-words font-semibold">{{ message.author_name || t('company_messages.author_' + message.author_type) }}</strong>
                  <span v-if="message.author_name">{{ t('company_messages.author_' + message.author_type) }}</span>
                  <time :datetime="message.created_at">{{ formatDateTime(message.created_at) }}</time>
                </header>
                <p v-if="message.body" class="whitespace-pre-wrap break-words text-sm text-neutral-900">{{ message.body }}</p>
                <div v-if="message.attachment_name" class="mt-1 flex flex-wrap items-center gap-2">
                  <button type="button" class="inline-flex max-w-full items-center gap-1 text-left text-sm font-medium text-primary-700 hover:underline"
                    @click="download(message)">
                    <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path :d="ICONS.download" /></svg>
                    <span class="min-w-0 break-words">{{ message.attachment_name }}</span>
                  </button>
                  <CompanyMessageIntakeButton :topic-id="conversation.id" :message-id="message.id"
                    :attachment-name="message.attachment_name" :author-type="message.author_type" />
                </div>
              </article>
            </li>
          </ol>
        </div>

        <form v-if="canWrite && (creating || (conversation && !conversation.is_archived)) && !editingWorkflow"
          class="space-y-3 p-4" :class="creating ? '' : 'border-t border-neutral-200'" @submit.prevent="submit">
          <CompanyMessageContext v-if="creating && pendingContext" :context="pendingContext" @loaded="nameInvoiceTopic" />
          <label v-if="creating" class="block text-sm font-medium">
            {{ t('company_messages.subject') }}
            <input v-model="title" type="text" required maxlength="180" :disabled="sending"
              class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" />
          </label>
          <label v-if="canManage && !creating" class="flex items-center gap-2 text-sm">
            <input v-model="internalNote" type="checkbox" :disabled="sending || updatingTopic" />
            {{ t('company_messages.internal_note_option') }}
          </label>
          <label class="block text-sm font-medium">
            {{ t(creating ? 'company_messages.description' : internalNote ? 'company_messages.internal_note' : 'company_messages.reply') }}
            <textarea v-model="body" :required="creating" maxlength="10000" :disabled="sending || updatingTopic" :rows="creating ? 5 : 3"
              class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" />
          </label>
          <label v-if="canManage && !internalNote" class="flex items-center gap-2 text-sm">
            <input v-model="expectsReply" type="checkbox" :disabled="sending || updatingTopic" />
            {{ t('company_messages.expects_reply') }}
          </label>
          <div v-if="creating && canManage" class="w-full text-sm font-medium sm:max-w-56">
            <label :for="dueInputId">{{ t('company_messages.optional_due_on') }}</label>
            <DateInput v-model="dueOn" :input-id="dueInputId" min="1000-01-01" max="9999-12-31"
              :disabled="sending || updatingTopic" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-2 py-2" />
          </div>
          <label v-if="creating && canManage" class="flex items-center gap-2 text-sm">
            <input v-model="notifyByEmail" type="checkbox" :disabled="sending || updatingTopic"
              data-test="company-message-create-email" />
            {{ t('company_messages.notify_by_email') }}
          </label>
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex min-w-0 flex-wrap items-center gap-2">
              <template v-if="!internalNote">
                <input ref="fileInput" type="file" class="hidden" :disabled="sending || updatingTopic" @change="chooseFile" />
                <button type="button" :class="btnOutline('neutral')" :disabled="sending || updatingTopic" @click="fileInput?.click()">
                  {{ t('company_messages.attach') }}
                </button>
                <span v-if="file" class="min-w-0 break-words text-sm text-neutral-600">{{ file.name }}</span>
                <button v-if="file" type="button" class="text-sm text-neutral-600 underline" :disabled="sending || updatingTopic" @click="removeFile">
                  {{ t('company_messages.remove_attachment') }}
                </button>
              </template>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <button v-if="creating" type="button" :class="btnOutline('neutral')" :disabled="sending"
                @click="cancelCreate()">{{ t('common.cancel') }}</button>
              <button type="submit" :class="btnFilled(internalNote ? 'warning' : 'primary')" :disabled="!canSend">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path :d="internalNote ? ICONS.lock : ICONS.send" /></svg>
                {{ t(creating ? 'company_messages.create' : internalNote ? 'company_messages.save_note' : 'company_messages.send') }}
              </button>
            </div>
          </div>
        </form>
      </section>
      <div v-else class="hidden rounded-lg border border-dashed border-neutral-200 p-8 text-center text-sm text-neutral-500 lg:block">
        {{ t('company_messages.select_topic') }}
      </div>
    </div>
    <ConfirmDialog v-if="confirmingDelete && conversation" :title="t('company_messages.delete_topic')"
      :message="t('company_messages.delete_confirmation', { title: conversation.title })"
      :confirm-label="t('company_messages.delete_topic')" variant="danger" :busy="updatingTopic"
      @cancel="closeDelete" @confirm="changeTopic(true)" />
  </div>
</template>
