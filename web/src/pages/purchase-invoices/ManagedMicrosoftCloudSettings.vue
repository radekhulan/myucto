<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import {
  portalPurchaseCloudSettingsApi, purchaseCloudSettingsApi, type MicrosoftCloudFolder, type MicrosoftCloudOptions, type PurchaseCloudConnections,
  type PurchaseCloudOneDriveLogin, type PurchaseCloudSettings,
} from '@/api/purchaseCloudSettings'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import MicrosoftFolderPicker from './MicrosoftFolderPicker.vue'

const props = defineProps<{ connections: PurchaseCloudConnections; portal?: boolean }>()
const cloudApi = props.portal ? portalPurchaseCloudSettingsApi : purchaseCloudSettingsApi
const emit = defineEmits<{ changed: [provider: 'onedrive' | 'sharepoint', state: PurchaseCloudSettings] }>()
const { t, te } = useI18n()
const options = ref<MicrosoftCloudOptions | null>(null)
const account = ref<'personal' | 'business'>(props.connections.sharepoint.config?.microsoft_managed ? 'business' : 'personal')
const provider = computed(() => account.value === 'personal' ? 'onedrive' : 'sharepoint')
const current = computed(() => props.connections[provider.value])
const connected = computed(() => Boolean(current.value.config?.microsoft_managed))
const login = ref<PurchaseCloudOneDriveLogin | null>(null)
const consent = ref<string | null>(null)
const authenticated = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const archive = ref(false)
const since = ref('')
const inputPath = ref<MicrosoftCloudFolder[]>([])
const archivePath = ref<MicrosoftCloudFolder[]>([])
const inputFolder = computed(() => inputPath.value.at(-1))
const archiveFolder = computed(() => archivePath.value.at(-1))
const inputButton = ref<HTMLButtonElement | null>(null)
const archiveButton = ref<HTMLButtonElement | null>(null)
const target = ref<'input' | 'archive' | null>(null)
const confirmDelete = ref(false)
const inputClass = 'block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm'
let active = true

onBeforeUnmount(() => { active = false })

async function run(operation: () => Promise<void>) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    await operation()
  } catch (caught) {
    const code = (caught as { response?: { data?: { error?: { code?: string } } } }).response?.data?.error?.code
    const key = code ? 'purchase_cloud.errors.' + code : ''
    error.value = key && te(key) ? t(key) : apiErrorMessage(caught)
  } finally {
    busy.value = false
  }
}

function reset() {
  archive.value = connected.value && Boolean(current.value.config?.archive)
  since.value = connected.value ? current.value.config?.import_since ?? '' : ''
  login.value = null
  consent.value = null
  authenticated.value = false
  target.value = null
  inputPath.value = []
  archivePath.value = []
  error.value = ''
  notice.value = ''
}

watch(account, reset, { immediate: true })
onMounted(() => void run(async () => { options.value = await cloudApi.microsoftOptions() }))

function startPersonal() {
  void run(async () => {
    login.value = await cloudApi.microsoft<PurchaseCloudOneDriveLogin>({
      command: 'personal_start', archive: archive.value,
    })
    authenticated.value = false
    target.value = null
    inputPath.value = []
    archivePath.value = []
  })
}

function finishPersonal() {
  const session = login.value?.session
  if (!session) return
  void run(async () => {
    const result = await cloudApi.microsoft<{ pending: boolean }>({ command: 'personal_poll', session })
    if (result.pending) {
      notice.value = t('purchase_cloud.onedrive_pending')
    } else {
      authenticated.value = true
      target.value = 'input'
    }
  })
}

function listFolders(parent: string | null, cursor: string | null) {
  const session = login.value?.session
  if (!session) throw new Error(t('purchase_cloud.microsoft.personal_unavailable'))
  return cloudApi.microsoft<{ folders: MicrosoftCloudFolder[]; next: string | null }>({
    command: 'personal_folders', session, parent, cursor,
  })
}

function closePicker() {
  const button = target.value === 'archive' ? archiveButton : inputButton
  target.value = null
  void nextTick(() => button.value?.focus())
}

function choose(path: MicrosoftCloudFolder[]) {
  if (target.value === 'archive') archivePath.value = path
  else inputPath.value = path
  closePicker()
}

function folderPath(path: MicrosoftCloudFolder[]) {
  return [t('purchase_cloud.microsoft.root'), ...path.map(folder => folder.name)].join(' / ')
}

function savePersonal() {
  const session = login.value?.session
  const folder = inputFolder.value?.id
  if (!session || !folder) return
  void run(async () => {
    const result = await cloudApi.microsoft<PurchaseCloudSettings>({
      command: 'personal_save', session, folder, archive: archiveFolder.value?.id ?? '', since: since.value || null,
    })
    if (!active) return
    emit('changed', 'onedrive', result)
    login.value = null
    authenticated.value = false
    target.value = null
    notice.value = t('purchase_cloud.verified')
  })
}

function saveBusiness() {
  void run(async () => {
    const result = await cloudApi.microsoft<PurchaseCloudSettings>({
      command: 'business_save', revision: current.value.revision, archive: archive.value, since: since.value || null,
    })
    if (!active) return
    emit('changed', 'sharepoint', result)
    notice.value = t('purchase_cloud.verified')
  })
}

function prepareBusinessConsent() {
  void run(async () => {
    const result = await cloudApi.microsoft<{ url: string }>({ command: 'business_consent' })
    consent.value = result.url
  })
}

function toggle() {
  const revision = current.value.revision
  const selectedProvider = provider.value
  if (!revision) return
  void run(async () => {
    const result = await cloudApi.setEnabled(revision, !current.value.enabled)
    if (active) emit('changed', selectedProvider, result)
  })
}

function remove() {
  confirmDelete.value = false
  const revision = current.value.revision
  const selectedProvider = provider.value
  if (!revision) return
  void run(async () => {
    const result = await cloudApi.remove(revision)
    if (!active) return
    emit('changed', selectedProvider, result)
    reset()
    notice.value = t('purchase_cloud.deleted', { service: t('purchase_cloud.microsoft.label') })
  })
}
</script>

<template>
  <div class="max-w-4xl space-y-4">
    <fieldset :disabled="busy" class="space-y-4 rounded-lg border border-neutral-200 bg-surface p-4 sm:p-5">
      <div class="grid gap-4 md:grid-cols-2">
        <label class="space-y-1 text-sm font-medium">
          <span>{{ t('purchase_cloud.microsoft.account') }}</span>
          <select v-model="account" :class="inputClass">
            <option value="personal">{{ t('purchase_cloud.microsoft.personal') }}</option>
            <option value="business">{{ t('purchase_cloud.microsoft.business') }}</option>
          </select>
        </label>
        <label class="space-y-1 text-sm font-medium">
          <span>{{ t('purchase_cloud.since') }}</span>
          <input v-model="since" type="date" :class="inputClass">
        </label>
      </div>

      <p v-if="current.revision && !connected" class="text-sm text-neutral-600">
        {{ t('purchase_cloud.microsoft.replace') }}
      </p>
      <template v-if="account === 'personal' && options?.personal">
        <label class="flex items-start gap-2 text-sm">
          <input v-model="archive" type="checkbox" :disabled="login !== null">
          {{ t('purchase_cloud.microsoft.move') }}
        </label>
        <p v-if="archive" class="text-sm text-neutral-600">{{ t('purchase_cloud.microsoft.write_consent') }}</p>
        <button v-if="!authenticated" type="button" :class="btnOutline('primary')" @click="startPersonal">
          {{ t('purchase_cloud.onedrive_connect') }}
        </button>
        <div v-if="login && !authenticated" class="space-y-2 rounded-lg border border-primary-200 bg-primary-50 p-3 text-sm">
          <p>{{ t('purchase_cloud.onedrive_instructions') }} <strong>{{ login.user_code }}</strong></p>
          <div class="flex flex-wrap gap-2">
            <a :href="login.verification_url" target="_blank" rel="noopener noreferrer" :class="btnOutline('primary')">
              {{ t('purchase_cloud.onedrive_open') }}
            </a>
            <button type="button" :class="btnOutline('primary')" @click="finishPersonal">
              {{ t('purchase_cloud.onedrive_finish') }}
            </button>
            <button type="button" :class="btnOutline('neutral')" @click="reset">{{ t('common.cancel') }}</button>
          </div>
        </div>
        <template v-if="authenticated">
          <div class="grid gap-3" :class="{ 'sm:grid-cols-2': archive }">
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2.5">
              <div class="min-w-0 space-y-1">
                <div class="text-sm font-medium">{{ t('purchase_cloud.microsoft.input_folder') }}</div>
                <p class="text-sm wrap-anywhere text-neutral-600" data-testid="onedrive-input-path">
                  {{ inputFolder ? folderPath(inputPath) : t('purchase_cloud.microsoft.folder_unselected') }}
                </p>
              </div>
              <button ref="inputButton" type="button" :class="btnOutline('neutral')" @click="target = 'input'">
                <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.folderOpen" /></svg>
                {{ t(inputFolder ? 'purchase_cloud.microsoft.change_input' : 'purchase_cloud.microsoft.choose_input') }}
              </button>
            </div>
            <div v-if="archive" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2.5">
              <div class="min-w-0 space-y-1">
                <div class="text-sm font-medium">{{ t('purchase_cloud.microsoft.archive_folder') }}</div>
                <p class="text-sm wrap-anywhere text-neutral-600" data-testid="onedrive-archive-path">
                  {{ archiveFolder ? folderPath(archivePath) : t('purchase_cloud.microsoft.folder_unselected') }}
                </p>
              </div>
              <button ref="archiveButton" type="button" :class="btnOutline('neutral')" @click="target = 'archive'">
                <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.folderOpen" /></svg>
                {{ t(archiveFolder ? 'purchase_cloud.microsoft.change_archive' : 'purchase_cloud.microsoft.choose_archive') }}
              </button>
            </div>
          </div>
          <div class="flex flex-wrap gap-2">
            <button type="button" :class="btnFilled('primary')" :disabled="!inputFolder || (archive && !archiveFolder)"
              @click="savePersonal">
              <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
              {{ t('common.save') }}
            </button>
            <button type="button" :class="btnOutline('neutral')" @click="reset">
              <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
              {{ t('common.cancel') }}
            </button>
          </div>
        </template>
      </template>

      <template v-else-if="account === 'business' && options?.business">
        <p class="text-sm"><strong>{{ t('purchase_cloud.folder') }}</strong> {{ options.business.folder_name }}</p>
        <label v-if="options.business.archive_available" class="flex items-start gap-2 text-sm">
          <input v-model="archive" type="checkbox">
          {{ t('purchase_cloud.microsoft.move') }} ({{ options.business.archive_name }})
        </label>
        <p class="text-sm text-neutral-600">{{ t('purchase_cloud.microsoft.business_help') }}</p>
        <div class="flex flex-wrap gap-2">
          <a v-if="consent" :href="consent" target="_blank" rel="noopener noreferrer" :class="btnOutline('neutral')">
            {{ t('purchase_cloud.microsoft.open_consent') }}
          </a>
          <button v-else type="button" :class="btnOutline('neutral')" @click="prepareBusinessConsent">
            {{ t('purchase_cloud.microsoft.prepare_consent') }}
          </button>
          <button type="button" :class="btnFilled('primary')" @click="saveBusiness">
            {{ t('purchase_cloud.microsoft.save_business') }}
          </button>
        </div>
      </template>

      <p v-else-if="options" class="text-sm text-neutral-600">
        {{ t(account === 'business' ? 'purchase_cloud.microsoft.business_unavailable' : 'purchase_cloud.microsoft.personal_unavailable') }}
      </p>
    </fieldset>

    <div v-if="connected" class="flex flex-wrap items-center gap-2 text-sm">
      <span>{{ t(current.enabled ? 'purchase_cloud.enabled' : current.paused ? 'purchase_cloud.paused' : 'purchase_cloud.disabled') }}</span>
      <button type="button" :disabled="busy" :class="btnOutline('neutral')" @click="toggle">
        {{ t(current.enabled ? 'purchase_cloud.pause' : current.paused ? 'purchase_cloud.resume' : 'purchase_cloud.start') }}
      </button>
      <button type="button" :disabled="busy" :class="btnOutline('danger')" @click="confirmDelete = true">
        {{ t('purchase_cloud.delete') }}
      </button>
    </div>
    <p v-if="notice" role="status" class="text-sm text-neutral-800">{{ notice }}</p>
    <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>
    <MicrosoftFolderPicker v-if="target" :kind="target"
      :initial-path="target === 'input' ? inputPath : archivePath"
      :excluded-folder-id="target === 'input' ? archiveFolder?.id : inputFolder?.id"
      :load-folders="listFolders" @close="closePicker" @select="choose" />
    <ConfirmDialog v-if="confirmDelete"
      :title="t('purchase_cloud.delete_title', { service: t('purchase_cloud.microsoft.label') })"
      :message="t('purchase_cloud.delete_confirm')" :confirm-label="t('purchase_cloud.delete')" variant="danger"
      @confirm="remove" @cancel="confirmDelete = false" />
  </div>
</template>
