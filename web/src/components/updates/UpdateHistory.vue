<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { updateApi, type ReleaseChanges, type UpdateRun } from '@/api/update'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formInput, formLabel } from '@/components/ui/formStyles'
import ReleaseList from '@/components/updates/ReleaseList.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import { useToast } from '@/composables/useToast'
import { apiErrorMessage } from '@/api/errors'
import { splitRecipients } from '@/components/updates/recipients'

const PAGE = 20
const { t, d } = useI18n()
const toast = useToast()
const items = ref<UpdateRun[]>([])
const total = ref(0)
const loading = ref(true)
const error = ref('')
const openId = ref<number | null>(null)
const changes = ref<ReleaseChanges | null>(null)
const changesError = ref('')
const recipients = ref('')
const sending = ref(false)

const STATUS_TONE: Record<UpdateRun['status'], string> = {
  running: 'bg-primary-100 text-primary-700',
  success: 'bg-success-50 text-success-700',
  failed: 'bg-danger-50 text-danger-600',
  unknown: 'bg-warning-50 text-warning-800',
  cancelled: 'bg-neutral-100 text-neutral-600',
}

async function load(append = false) {
  loading.value = true
  error.value = ''
  try {
    const page = await updateApi.history(PAGE, append ? items.value.length : 0)
    items.value = append ? [...items.value, ...page.items] : page.items
    total.value = page.total
  } catch (e) {
    error.value = apiErrorMessage(e, t('updates.history_load_failed'))
  } finally {
    loading.value = false
  }
}
onMounted(() => load())

async function toggle(run: UpdateRun) {
  if (openId.value === run.id) { openId.value = null; return }
  openId.value = run.id
  changes.value = null
  changesError.value = ''
  recipients.value = [...new Set(run.deliveries.map(x => x.recipient))].join(', ')
  try {
    const result = await updateApi.changes(run.from_version, run.target_version)
    if (openId.value === run.id) changes.value = result
  } catch (e) {
    if (openId.value === run.id) changesError.value = apiErrorMessage(e, t('updates.changes_load_failed'))
  }
}

async function send(run: UpdateRun) {
  if (sending.value) return
  sending.value = true
  try {
    const list = splitRecipients(recipients.value)
    const result = await updateApi.sendRun(run.id, list.length ? list : undefined)
    if (result.sent.length) toast.success(t('updates.mail_sent', { recipients: result.sent.join(', ') }))
    for (const f of result.failed) toast.error(t('updates.mail_failed', { recipient: f.recipient, error: f.error }))
    const page = await updateApi.history(Math.min(100, Math.max(PAGE, items.value.length)))
    items.value = page.items
    total.value = page.total
  } catch (e) {
    toast.error(apiErrorMessage(e, t('updates.mail_send_failed')))
  } finally {
    sending.value = false
  }
}

function when(value: string | null): string {
  return value ? d(new Date(value), { dateStyle: 'medium', timeStyle: 'short' }) : '-'
}
</script>

<template>
  <div>
    <p class="mb-3 text-sm text-neutral-500">{{ t('updates.history_hint') }}</p>
    <div v-if="error" class="rounded-md border border-danger-500/40 bg-danger-50 p-4 text-sm text-danger-600">
      {{ error }}
      <button type="button" class="ml-2 cursor-pointer underline" @click="load()">{{ t('common.retry') }}</button>
    </div>
    <p v-else-if="loading && !items.length" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <EmptyState v-else-if="!items.length" :title="t('updates.history_empty')" />
    <ul v-else class="divide-y divide-neutral-200 overflow-hidden rounded-lg border border-neutral-200 bg-surface">
      <li v-for="run in items" :key="run.id" :data-run="run.id">
        <button type="button" class="flex w-full cursor-pointer items-start gap-3 px-4 py-3 text-left hover:bg-neutral-50" :aria-expanded="openId === run.id" @click="toggle(run)">
          <svg class="mt-1 h-4 w-4 shrink-0 text-neutral-400 transition-transform" :class="{ '-rotate-90': openId !== run.id }" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevron" /></svg>
          <span class="min-w-0 flex-1">
            <span class="flex flex-wrap items-center gap-2">
              <span class="font-semibold text-neutral-900 tabular-nums">{{ run.from_version }} → {{ run.target_version }}</span>
              <span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="STATUS_TONE[run.status]">{{ t(`updates.run_status_${run.status}`) }}</span>
            </span>
            <span class="mt-0.5 block text-sm text-neutral-600">
              {{ when(run.started_at) }} · {{ t(`updates.run_method_${run.method}`) }}<template v-if="run.requested_by"> · {{ run.requested_by }}</template>
            </span>
          </span>
        </button>
        <div v-if="openId === run.id" class="space-y-4 px-4 pb-4 pl-11 text-sm">
          <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
            <dt class="text-neutral-500">{{ t('updates.environment') }}</dt>
            <dd>{{ t(run.environment === 'docker' ? 'updates.env_docker' : 'updates.env_native') }}</dd>
            <dt class="text-neutral-500">{{ t('updates.applied_at') }}</dt><dd>{{ when(run.finished_at) }}</dd>
            <dt class="text-neutral-500">{{ t('updates.run_result_version') }}</dt><dd>{{ run.result_version ?? '-' }}</dd>
          </dl>
          <p v-if="run.message" class="rounded-md bg-neutral-50 p-3 break-words text-neutral-700">{{ run.message }}</p>

          <div>
            <h3 class="mb-2 font-semibold text-neutral-900">{{ t('updates.changes_title', { from: run.from_version, to: run.target_version }) }}</h3>
            <p v-if="changesError" class="text-danger-600">{{ changesError }}</p>
            <p v-else-if="!changes" class="text-neutral-500">{{ t('common.loading') }}</p>
            <template v-else>
              <p v-if="!changes.complete" class="mb-2 rounded-md border border-warning-200 bg-warning-50 p-3 text-warning-900">{{ t('updates.changes_incomplete') }}</p>
              <ReleaseList v-if="changes.releases.length" :releases="changes.releases" />
              <p v-else class="text-neutral-500">{{ t('updates.changes_none') }}</p>
            </template>
          </div>

          <div v-if="run.deliveries.length">
            <h3 class="mb-1 font-semibold text-neutral-900">{{ t('updates.deliveries_title') }}</h3>
            <ul class="space-y-1">
              <li v-for="(x, i) in run.deliveries" :key="i">
                {{ x.recipient }}: {{ t(`updates.delivery_${x.status}`) }}<template v-if="x.sent_at"> ({{ when(x.sent_at) }})</template>
                <span v-if="x.error" class="block break-words text-xs text-danger-600">{{ x.error }}</span>
              </li>
            </ul>
          </div>

          <form v-if="run.status !== 'running'" class="flex flex-wrap items-end gap-2" @submit.prevent="send(run)">
            <label :class="[formLabel, 'flex-1 basis-64']">{{ t('updates.recipients') }}
              <input v-model="recipients" type="text" :class="formInput" :placeholder="t('updates.send_recipients_placeholder')" />
            </label>
            <button type="submit" :class="btnFilled('primary')" :disabled="sending" data-test="run-send">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.send" /></svg>
              {{ t('updates.send_overview') }}
            </button>
          </form>
        </div>
      </li>
    </ul>
    <div v-if="items.length < total" class="mt-3 text-center">
      <button type="button" :class="btnOutline('neutral')" :disabled="loading" @click="load(true)">{{ t('whats_new.load_more') }}</button>
    </div>
  </div>
</template>
