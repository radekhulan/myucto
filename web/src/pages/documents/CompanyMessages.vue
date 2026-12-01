<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { isAxiosError } from 'axios'
import { companyMessagesApi, companyMessagesPath, type CompanyMessage, type CompanyMessageList, type CompanyMessageTopic } from '@/api/companyMessages'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formatDateTime } from '@/composables/useFormat'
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
const view = computed<CompanyMessageList>(() => {
  if (route.query.archived === '1') return 'archived'
  return route.query.unread === '1' ? 'unread' : 'active'
})
const selectedId = computed(() => {
  const value = typeof route.query.topic === 'string' ? Number(route.query.topic) : 0
  return Number.isSafeInteger(value) && value > 0 ? value : null
})
const creating = ref(false)
const topics = ref<CompanyMessageTopic[]>([])
const topicBefore = ref<number | null>(null)
const loadingTopics = ref(false)
const topicError = ref(false)
const conversation = ref<Awaited<ReturnType<typeof companyMessagesApi.get>> | null>(null)
const loadingConversation = ref(false)
const conversationError = ref('')
const confirmingDelete = ref(false)
const updatingTopic = ref(false)
const scrollArea = ref<HTMLElement | null>(null)
const sending = ref(false)
const title = ref('')
const body = ref('')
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
  { key: 'archive', label: t(conversation.value?.is_archived ? 'company_messages.restore_topic' : 'company_messages.archive_topic'),
    icon: 'archive', tier: 'primary', variant: 'neutral', show: canWrite.value,
    disabled: sending.value || updatingTopic.value, run: () => changeTopic(false) },
  { key: 'delete', label: t('company_messages.delete_topic'), icon: 'trash', tier: 'secondary', variant: 'danger',
    show: canDelete.value, disabled: sending.value || updatingTopic.value, run: () => { confirmingDelete.value = true } },
])
const canSend = computed(() => canWrite.value && !sending.value && !updatingTopic.value && (creating.value
  ? !!title.value.trim() && !!body.value.trim()
  : !!conversation.value && !conversation.value.is_archived && (!!body.value.trim() || !!file.value)))

function errorText(error: unknown): string {
  return isAxiosError(error) ? error.response?.data?.error?.message || t('common.error') : t('common.error')
}

function topicRoute(id: number | null, list = view.value) {
  return {
    path: companyMessagesPath,
    query: { unread: list === 'unread' ? '1' : undefined, archived: list === 'archived' ? '1' : undefined, topic: id ?? undefined },
  }
}

function clearDraft() {
  title.value = ''
  body.value = ''
  removeFile()
}

function startCreate() {
  clearDraft()
  creating.value = true
}

function cancelCreate() {
  creating.value = false
  clearDraft()
}

function openTopic(event: MouseEvent) {
  if (sending.value || updatingTopic.value) event.preventDefault()
  else if (creating.value) cancelCreate()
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
    const result = await companyMessagesApi.list(view.value, before)
    if (revision !== listRevision) return
    if (before) {
      const shown = new Set(topics.value.map(topic => topic.id))
      topics.value.push(...result.items.filter(topic => !shown.has(topic.id)))
      topicBefore.value = result.next_before
    } else {
      topics.value = result.items
      topicBefore.value = result.next_before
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
    const changed = last !== previous?.messages.at(-1)?.id
    conversation.value = result
    conversationError.value = ''
    await nextTick()
    if (revision !== conversationRevision) return
    if (changed && scrollArea.value) scrollArea.value.scrollTop = scrollArea.value.scrollHeight
    if (!result.is_archived && last > latestMarked && paneActive.value && !document.hidden && !creating.value) {
      await companyMessagesApi.markRead(id, last)
      if (revision !== conversationRevision) return
      latestMarked = last
      if (view.value === 'unread') topics.value = topics.value.filter(topic => topic.id !== id || topic.last_message_id > last)
      else topics.value.forEach(topic => {
        if (topic.id === id && topic.last_message_id <= last) topic.unread = false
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
  sending.value = true
  try {
    const result = await companyMessagesApi.send(id, title.value.trim(), body.value.trim(), file.value)
    if (supplier.currentSupplierId !== companyId || selectedId.value !== previousSelection || creating.value !== newTopic) return
    clearDraft()
    creating.value = false
    if (id === null) await router.push(topicRoute(result.topic_id, 'active'))
    else if (id === selectedId.value) await loadConversation()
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
    const nextView = remove ? view.value : archived ? 'archived' : 'active'
    const sameView = nextView === view.value
    if (!remove && conversation.value) conversation.value.is_archived = archived
    await router.replace(topicRoute(remove ? null : topic.id, nextView))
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
  const area = scrollArea.value
  if (!creating.value && !loadingConversation.value && conversation.value
      && area && area.scrollHeight - area.clientHeight - area.scrollTop < 32) {
    void loadConversation(undefined, true)
  }
}

watch([view, () => supplier.currentSupplierId], () => {
  topics.value = []
  topicBefore.value = null
  topicError.value = false
  void loadTopics()
}, { immediate: true })

watch([selectedId, () => supplier.currentSupplierId], () => {
  ++conversationRevision
  conversation.value = null
  conversationError.value = ''
  confirmingDelete.value = false
  loadingConversation.value = false
  latestMarked = 0
  creating.value = false
  clearDraft()
  if (selectedId.value) void loadConversation()
}, { immediate: true })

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
      <section
        class="min-w-0 overflow-hidden rounded-lg border border-neutral-200 bg-surface"
        :class="selectedId || creating ? 'hidden lg:block' : ''"
        :aria-label="t('company_messages.topics')"
      >
        <label class="flex flex-wrap items-center gap-2 border-b border-neutral-200 p-3 text-sm text-neutral-700">
          {{ t('company_messages.show_topics') }}
          <select :value="view" :disabled="sending || updatingTopic" class="min-w-0 flex-1 rounded-md border border-neutral-300 bg-surface px-2 py-1.5"
            @change="router.push(topicRoute(null, ($event.target as HTMLSelectElement).value as CompanyMessageList))">
            <option value="active">{{ t('company_messages.active_topics') }}</option>
            <option value="unread">{{ t('company_messages.unread_only') }}</option>
            <option value="archived">{{ t('company_messages.archived_topics') }}</option>
          </select>
        </label>
        <div v-if="topicError" class="p-3 text-sm text-danger-700" role="alert">
          {{ t('common.error') }}
          <button type="button" class="ml-2 underline" @click="loadTopics()">{{ t('company_messages.retry') }}</button>
        </div>
        <p v-else-if="loadingTopics && !topics.length" class="p-4 text-sm text-neutral-500" role="status">{{ t('common.loading') }}</p>
        <p v-else-if="!topics.length" class="p-4 text-sm text-neutral-500">
          {{ t(view === 'unread' ? 'company_messages.no_unread' : view === 'archived' ? 'company_messages.no_archived' : 'company_messages.no_topics') }}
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
              <time class="text-xs text-neutral-500" :datetime="topic.last_activity_at">{{ formatDateTime(topic.last_activity_at) }}</time>
            </RouterLink>
          </li>
        </ul>
        <button v-if="topicBefore" type="button" :class="btnOutline('neutral')" class="m-3" :disabled="loadingTopics"
          @click="loadTopics(topicBefore)">{{ t('company_messages.more_topics') }}</button>
      </section>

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
                :class="message.author_id === auth.user?.id ? 'border-primary-100 bg-primary-50' : 'border-neutral-200 bg-neutral-50'">
                <header class="mb-1 flex flex-wrap items-baseline gap-x-2 text-xs text-neutral-600">
                  <strong class="break-words font-semibold">{{ message.author_name || t('company_messages.author_' + message.author_type) }}</strong>
                  <span v-if="message.author_name">{{ t('company_messages.author_' + message.author_type) }}</span>
                  <time :datetime="message.created_at">{{ formatDateTime(message.created_at) }}</time>
                </header>
                <p v-if="message.body" class="whitespace-pre-wrap break-words text-sm text-neutral-900">{{ message.body }}</p>
                <button v-if="message.attachment_name" type="button" class="mt-1 inline-flex max-w-full items-center gap-1 text-left text-sm font-medium text-primary-700 hover:underline"
                  @click="download(message)">
                  <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path :d="ICONS.download" /></svg>
                  <span class="min-w-0 break-words">{{ message.attachment_name }}</span>
                </button>
              </article>
            </li>
          </ol>
        </div>

        <form v-if="canWrite && (creating || (conversation && !conversation.is_archived))" class="space-y-3 p-4" :class="creating ? '' : 'border-t border-neutral-200'" @submit.prevent="submit">
          <label v-if="creating" class="block text-sm font-medium">
            {{ t('company_messages.subject') }}
            <input v-model="title" type="text" required maxlength="180" :disabled="sending"
              class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" />
          </label>
          <label class="block text-sm font-medium">
            {{ t(creating ? 'company_messages.description' : 'company_messages.reply') }}
            <textarea v-model="body" :required="creating" maxlength="10000" :disabled="sending || updatingTopic" :rows="creating ? 5 : 3"
              class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" />
          </label>
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex min-w-0 flex-wrap items-center gap-2">
              <input ref="fileInput" type="file" class="hidden" :disabled="sending || updatingTopic" @change="chooseFile" />
              <button type="button" :class="btnOutline('neutral')" :disabled="sending || updatingTopic" @click="fileInput?.click()">
                {{ t('company_messages.attach') }}
              </button>
              <span v-if="file" class="min-w-0 break-words text-sm text-neutral-600">{{ file.name }}</span>
              <button v-if="file" type="button" class="text-sm text-neutral-600 underline" :disabled="sending || updatingTopic" @click="removeFile">
                {{ t('company_messages.remove_attachment') }}
              </button>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <button v-if="creating" type="button" :class="btnOutline('neutral')" :disabled="sending"
                @click="cancelCreate">{{ t('common.cancel') }}</button>
              <button type="submit" :class="btnFilled('primary')" :disabled="!canSend">
                {{ t(creating ? 'company_messages.create' : 'company_messages.send') }}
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
