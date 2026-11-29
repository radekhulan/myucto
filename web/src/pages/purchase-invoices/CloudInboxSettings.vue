<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  portalPurchaseCloudSettingsApi,
  purchaseCloudSettingsApi,
  type PurchaseCloudConnections,
  type PurchaseCloudOneDriveLogin,
  type PurchaseCloudProvider,
  type PurchaseCloudSettings,
  type PurchaseCloudSource,
} from '@/api/purchaseCloudSettings'
import { apiErrorMessage } from '@/api/errors'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import { btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formatDateTime } from '@/composables/useFormat'
import { useCloudInboxAccess } from '@/composables/useCloudInboxAccess'
import { useSupplierStore } from '@/stores/supplier'
import ManagedMicrosoftCloudSettings from './ManagedMicrosoftCloudSettings.vue'

const { t, te } = useI18n()
const props = defineProps<{ portal?: boolean }>()
const supplier = useSupplierStore()
const { canManageStaff, canManagePortal } = useCloudInboxAccess()
const canManage = computed(() => props.portal ? canManagePortal.value : canManageStaff.value)
const cloudApi = props.portal ? portalPurchaseCloudSettingsApi : purchaseCloudSettingsApi

const emptySource = (provider: PurchaseCloudProvider): PurchaseCloudSource => ({
  provider, folder: '', archive: '', drive_id: '', library_url: '', tenant_id: '', client_id: '', import_since: null,
})

const form = reactive(emptySource('google'))
const selection = ref<PurchaseCloudProvider | 'microsoft'>('google')
const secrets = reactive({ credential: '', certificate: '', private_key: '' })
const connections = ref<PurchaseCloudConnections | null>(null)
const state = computed(() => connections.value?.[form.provider] ?? null)
const login = ref<PurchaseCloudOneDriveLogin | null>(null)
const deleteRevision = ref<string | null>(null)
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
let generation = 0

const providerOptions = [
  { value: 'google', label: 'purchase_cloud.google' },
  { value: 'sharepoint', label: 'purchase_cloud.sharepoint' },
  { value: 'onedrive', label: 'purchase_cloud.onedrive' },
] as const
const providerTitle = computed(() => t(providerOptions.find(option => option.value === form.provider)!.label))
const dirty = computed(() => JSON.stringify(form) !== JSON.stringify(state.value?.config ?? emptySource(form.provider))
  || Object.values(secrets).some(Boolean))
const importAction = computed(() => {
  if (state.value?.enabled) return 'purchase_cloud.pause'
  return state.value?.paused ? 'purchase_cloud.resume' : 'purchase_cloud.start'
})
const importStatus = computed(() => {
  if (state.value?.enabled) return 'purchase_cloud.enabled'
  return state.value?.paused ? 'purchase_cloud.paused' : 'purchase_cloud.disabled'
})
const inputClass = 'block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm'
const providerHelp = {
  google: 'purchase_cloud.google_help',
  sharepoint: 'purchase_cloud.sharepoint_help',
  onedrive: 'purchase_cloud.onedrive_help',
} as const

function optionLabel(option: (typeof providerOptions)[number]): string {
  const current = connections.value?.[option.value]
  const label = t(option.label)
  if (!current?.revision) return label
  if (current.enabled) return `${label} (${t('purchase_cloud.provider_active')})`
  if (current.paused) return `${label} (${t('purchase_cloud.provider_paused')})`
  return `${label} (${t('purchase_cloud.provider_configured')})`
}

function update(value: PurchaseCloudSettings) {
  if (connections.value) connections.value[form.provider] = value
}

function apply(value: PurchaseCloudSettings) {
  update(value)
  Object.assign(form, value.config ?? emptySource(form.provider))
  secrets.credential = ''
  secrets.certificate = ''
  secrets.private_key = ''
  login.value = null
}

function message(caught: unknown, failureKey?: string): string {
  const code = (caught as { response?: { data?: { error?: { code?: string } | string; code?: string } } })?.response?.data
  const value = typeof code?.error === 'object' ? code.error.code : code?.code ?? code?.error
  const errorCode = value === 'remote_http_401' && state.value?.config?.provider === 'sharepoint'
    ? 'sharepoint_remote_http_401'
    : value
  const key = typeof errorCode === 'string' ? `purchase_cloud.errors.${errorCode}` : ''
  const detail = key && te(key) ? t(key) : ''
  if (failureKey) return detail ? `${t(failureKey)} ${detail}` : t(failureKey)
  return detail || apiErrorMessage(caught)
}

async function load() {
  const current = ++generation
  connections.value = null
  login.value = null
  deleteRevision.value = null
  Object.assign(form, emptySource('google'))
  selection.value = 'google'
  secrets.credential = ''
  secrets.certificate = ''
  secrets.private_key = ''
  error.value = ''
  notice.value = ''
  busy.value = false
  if (!canManage.value) return
  loading.value = true
  try {
    const value = await cloudApi.getAll()
    if (current !== generation) return
    connections.value = value
    const preferred = providerOptions.find(option => value[option.value].enabled)
      ?? providerOptions.find(option => value[option.value].revision)
    form.provider = preferred?.value ?? 'google'
    selection.value = value[form.provider].config?.microsoft_managed ? 'microsoft' : form.provider
    apply(value[form.provider])
  } catch (caught) {
    if (current === generation) error.value = message(caught)
  } finally {
    if (current === generation) loading.value = false
  }
}

async function run(action: (current: number) => Promise<unknown>, failureKey?: string) {
  if (busy.value) return
  const current = generation
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    await action(current)
  } catch (caught) {
    if (current === generation) error.value = message(caught, failureKey)
  } finally {
    if (current === generation) busy.value = false
  }
}

function changeProvider() {
  ++generation
  deleteRevision.value = null
  busy.value = false
  error.value = ''
  notice.value = ''
  if (selection.value !== 'microsoft') {
    form.provider = selection.value
    if (state.value) apply(state.value)
  }
}

function updateMicrosoft(provider: 'onedrive' | 'sharepoint', value: PurchaseCloudSettings) {
  if (connections.value) connections.value[provider] = value
}

function save() {
  void run(async current => {
    const result = await cloudApi.save({
      ...form, ...secrets, import_since: form.import_since || null, revision: state.value?.revision ?? null,
    })
    if (current !== generation) return
    apply(result)
    notice.value = t('purchase_cloud.saved')
  })
}

function verify() {
  const revision = state.value?.revision
  if (!revision) return
  void run(async current => {
    const result = await cloudApi.verify(revision)
    if (current !== generation) return
    apply(result)
    notice.value = t('purchase_cloud.verified')
  }, 'purchase_cloud.verify_failed')
}

function toggle(enabled: boolean) {
  const revision = state.value?.revision
  if (!revision) return
  void run(async current => {
    const result = await cloudApi.setEnabled(revision, enabled)
    if (current === generation) update(result)
  }, enabled ? 'purchase_cloud.start_failed' : 'purchase_cloud.pause_failed')
}

function remove() {
  const revision = deleteRevision.value
  deleteRevision.value = null
  if (!revision) return
  void run(async current => {
    const result = await cloudApi.remove(revision)
    if (current !== generation) return
    apply(result)
    notice.value = t('purchase_cloud.deleted', { service: providerTitle.value })
  })
}

function startOneDrive() {
  const revision = state.value?.revision
  if (!revision) return
  void run(async current => {
    const result = await cloudApi.startOneDrive(revision)
    if (current === generation) login.value = result
  })
}

function finishOneDrive() {
  const revision = state.value?.revision
  const session = login.value?.session
  if (!revision || !session) return
  void run(async current => {
    const result = await cloudApi.pollOneDrive(revision, session)
    if (current !== generation) return
    if (result.pending) {
      notice.value = t('purchase_cloud.onedrive_pending')
    } else {
      apply(result.settings)
      notice.value = t('purchase_cloud.verified')
    }
  })
}

watch([() => supplier.currentSupplierId, canManage], load, { immediate: true })
</script>

<template>
  <div class="space-y-4">
    <header class="flex max-w-4xl flex-wrap items-start justify-between gap-2">
      <div>
        <h1 class="text-2xl font-semibold">{{ t('purchase_cloud.title') }}</h1>
        <p class="mt-1 text-sm text-neutral-500">{{ t('purchase_cloud.description') }}</p>
      </div>
      <a href="/manual?ch=23_Prijate_faktury#prijem-z-cloudove-slozky" target="_blank" rel="noopener"
        class="text-sm font-medium text-primary-700 underline hover:text-primary-900">
        {{ t('purchase_cloud.manual_link') }}
      </a>
    </header>

    <p v-if="!canManage" class="rounded-lg border border-neutral-200 bg-surface p-4 text-sm text-neutral-600">
      {{ t('purchase_cloud.no_access') }}
    </p>
    <p v-else-if="loading" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <div v-else-if="!state" class="flex items-center gap-3 text-sm">
      <p role="alert" class="text-danger-700">{{ error }}</p>
      <button type="button" :class="btnOutline('neutral')" @click="load">{{ t('purchase_email.retry') }}</button>
    </div>
    <template v-else>
      <label class="block max-w-sm space-y-1 text-sm font-medium">
        <span>{{ t('purchase_cloud.provider') }}</span>
        <select v-model="selection" :class="inputClass" :disabled="busy" @change="changeProvider">
          <option v-for="option in providerOptions" :key="option.value" :value="option.value">{{ optionLabel(option) }}</option>
          <option value="microsoft">{{ t('purchase_cloud.microsoft.label') }}</option>
        </select>
      </label>
      <ManagedMicrosoftCloudSettings v-if="selection === 'microsoft' && connections"
        :key="supplier.currentSupplierId" :connections="connections" :portal="portal" @changed="updateMicrosoft" />
    <form v-else class="max-w-4xl space-y-4" @submit.prevent="save">
      <fieldset :disabled="busy" class="space-y-4 rounded-lg border border-neutral-200 bg-surface p-4 sm:p-5">
        <div class="grid gap-4 md:grid-cols-2">
          <label class="space-y-1 text-sm font-medium">
            <span>{{ t('purchase_cloud.since') }}</span>
            <input v-model="form.import_since" type="date" :class="inputClass">
            <span class="block text-xs font-normal text-neutral-500">{{ t('purchase_cloud.since_hint') }}</span>
          </label>
          <label class="space-y-1 text-sm font-medium">
            <span>{{ t('purchase_cloud.folder') }}</span>
            <input v-model.trim="form.folder" required maxlength="4096" :class="inputClass" autocomplete="off" spellcheck="false">
            <span class="block text-xs font-normal text-neutral-500">{{ t('purchase_cloud.folder_hint') }}</span>
          </label>
          <label class="space-y-1 text-sm font-medium">
            <span>{{ t('purchase_cloud.archive') }}</span>
            <input v-model.trim="form.archive" maxlength="4096" :class="inputClass" autocomplete="off" spellcheck="false">
            <span class="block text-xs font-normal text-neutral-500">{{ t('purchase_cloud.archive_hint') }}</span>
          </label>
        </div>

        <p class="rounded-md bg-neutral-50 px-3 py-2.5 text-sm text-neutral-700">
          {{ t(providerHelp[form.provider]) }}
        </p>

        <div v-if="form.provider !== 'google'" class="grid gap-4 border-t border-neutral-200 pt-4 md:grid-cols-2">
          <label class="space-y-1 text-sm font-medium">
            <span>{{ t('purchase_cloud.client_id') }}</span>
            <input v-model.trim="form.client_id" required maxlength="36" :class="inputClass" autocomplete="off" spellcheck="false">
          </label>
          <label v-if="form.provider === 'sharepoint'" class="space-y-1 text-sm font-medium">
            <span>{{ t('purchase_cloud.tenant_id') }}</span>
            <input v-model.trim="form.tenant_id" required maxlength="36" :class="inputClass" autocomplete="off" spellcheck="false">
          </label>
          <label class="space-y-1 text-sm font-medium">
            <span>{{ t(form.provider === 'sharepoint' ? 'purchase_cloud.library_id' : 'purchase_cloud.drive_id') }}</span>
            <input v-model.trim="form.drive_id" :required="form.provider === 'sharepoint'" maxlength="255" :class="inputClass"
              autocomplete="off" spellcheck="false">
          </label>
          <label v-if="form.provider === 'sharepoint'" class="space-y-1 text-sm font-medium">
            <span>{{ t('purchase_cloud.library_url') }}</span>
            <input v-model.trim="form.library_url" type="url" maxlength="2048" :class="inputClass" autocomplete="off" spellcheck="false">
          </label>
        </div>

        <div v-if="form.provider !== 'onedrive'" class="space-y-3 border-t border-neutral-200 pt-4">
          <p v-if="state.credentials_saved && state.config?.provider === form.provider" class="text-sm text-neutral-600">
            {{ t('purchase_cloud.credentials_saved') }}
          </p>
          <label v-if="form.provider === 'google'" class="block space-y-1 text-sm font-medium">
            <span>{{ t('purchase_cloud.google_credentials') }}</span>
            <textarea v-model="secrets.credential" rows="3" maxlength="65000" :class="inputClass" autocomplete="off" spellcheck="false" />
            <span class="block text-xs font-normal text-neutral-500">{{ t('purchase_cloud.google_credentials_hint') }}</span>
          </label>
          <div v-else class="grid gap-4 md:grid-cols-2">
            <label class="space-y-1 text-sm font-medium">
              <span>{{ t('purchase_cloud.certificate') }}</span>
              <textarea v-model="secrets.certificate" rows="3" maxlength="32000" :class="inputClass" autocomplete="off" spellcheck="false" />
            </label>
            <label class="space-y-1 text-sm font-medium">
              <span>{{ t('purchase_cloud.private_key') }}</span>
              <textarea v-model="secrets.private_key" rows="3" maxlength="32000" :class="inputClass" autocomplete="off" spellcheck="false" />
            </label>
          </div>
        </div>
      </fieldset>

      <div v-if="login && !dirty" class="space-y-2 rounded-lg border border-primary-200 bg-primary-50 p-4 text-sm">
        <p>{{ t('purchase_cloud.onedrive_instructions') }} <strong class="tracking-wide">{{ login.user_code }}</strong></p>
        <div class="flex flex-wrap gap-2">
          <a :href="login.verification_url" target="_blank" rel="noopener noreferrer" :class="btnOutline('primary')">
            {{ t('purchase_cloud.onedrive_open') }}
          </a>
          <button type="button" :disabled="busy" :class="btnOutline('primary')" @click="finishOneDrive">
            {{ t('purchase_cloud.onedrive_finish') }}
          </button>
        </div>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <button type="submit" :disabled="busy || !dirty" :class="btnFilled('primary')">{{ t('common.save') }}</button>
        <button v-if="form.provider === 'onedrive'" type="button" :disabled="busy || dirty || !state.revision"
          :class="btnOutline('primary')" @click="startOneDrive">{{ t('purchase_cloud.onedrive_connect') }}</button>
        <button v-if="form.provider !== 'onedrive' || state.verified_at" type="button" :disabled="busy || dirty || !state.revision"
          :class="btnOutline('neutral')" @click="verify">{{ t('purchase_cloud.verify') }}</button>
        <button v-if="state.verified_at" type="button" :disabled="busy || (!state.enabled && dirty)"
          :class="btnOutline('neutral')" @click="toggle(!state.enabled)">
          {{ t(importAction) }}
        </button>
        <button v-if="state.revision" type="button" :disabled="busy" :class="btnOutline('danger')"
          @click="deleteRevision = state.revision">{{ t('purchase_cloud.delete') }}</button>
      </div>
      <div class="space-y-1 text-sm">
        <p v-if="state.revision" :class="state.enabled ? 'text-success-700' : 'text-neutral-600'">
          {{ t(importStatus) }}
        </p>
        <p v-if="state.verified_at" class="text-neutral-600">
          {{ t('purchase_cloud.verified_time', { time: formatDateTime(state.verified_at) }) }}
        </p>
        <p v-if="dirty && state.enabled" class="text-warning-700">{{ t('purchase_cloud.edit_disables') }}</p>
        <p v-if="notice" role="status" class="text-neutral-800">{{ notice }}</p>
        <p v-if="error" role="alert" class="text-danger-700">{{ error }}</p>
      </div>
    </form>
    </template>
    <ConfirmDialog v-if="deleteRevision"
      :title="t('purchase_cloud.delete_title', { service: providerTitle })"
      :message="t('purchase_cloud.delete_confirm')"
      :confirm-label="t('purchase_cloud.delete')"
      variant="danger"
      @confirm="remove"
      @cancel="deleteRevision = null" />
  </div>
</template>
