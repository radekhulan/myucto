<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import {
  portalPurchaseCloudSettingsApi, purchaseCloudSettingsApi, type MicrosoftCloudFolder, type MicrosoftCloudOptions, type PurchaseCloudConnections,
  type PurchaseCloudOneDriveLogin, type PurchaseCloudSettings,
} from '@/api/purchaseCloudSettings'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import MicrosoftFolderPicker from './MicrosoftFolderPicker.vue'
import CloudConnectionOverview from './CloudConnectionOverview.vue'

const props = defineProps<{
  connections: PurchaseCloudConnections
  portal?: boolean
  initialAccount?: 'personal' | 'business'
  businessConsentReturned?: boolean
}>()
const cloudApi = props.portal ? portalPurchaseCloudSettingsApi : purchaseCloudSettingsApi
const emit = defineEmits<{ changed: [provider: 'onedrive' | 'sharepoint', state: PurchaseCloudSettings] }>()
const { t, te } = useI18n()
const options = ref<MicrosoftCloudOptions | null>(null)
const personal = props.connections.onedrive
const business = props.connections.sharepoint
const initialAccount = business.config?.microsoft_managed
  && (!personal.config?.microsoft_managed || (business.enabled && !personal.enabled)) ? 'business' : 'personal'
const account = ref(props.initialAccount ?? initialAccount)
const work = computed(() => account.value === 'business')
const loginAvailable = computed(() => work.value ? options.value?.work : options.value?.personal)
const provider = computed(() => account.value === 'personal' ? 'onedrive' : 'sharepoint')
const current = computed(() => props.connections[provider.value])
const connected = computed(() => Boolean(current.value.config?.microsoft_managed))
const configuring = ref(false)
const login = ref<PurchaseCloudOneDriveLogin | null>(null)
const consentFallback = ref<string | null>(null)
const authenticated = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const archive = ref(false)
const since = ref('')
const workLocation = ref<'onedrive' | 'sharepoint'>('onedrive')
const choosingLibrary = ref(false)
const siteSearch = ref('')
const activeSiteSearch = ref('')
const sites = ref<MicrosoftCloudFolder[]>([])
const libraries = ref<MicrosoftCloudFolder[]>([])
const siteCursor = ref<string | null>(null)
const libraryCursor = ref<string | null>(null)
const selectedSite = ref('')
const selectedLibrary = ref('')
const businessFolders = reactive({ drive_id: '', folder: '', archive_folder: '' })
const inputPath = ref<MicrosoftCloudFolder[]>([])
const archivePath = ref<MicrosoftCloudFolder[]>([])
const inputFolder = computed(() => inputPath.value.at(-1))
const archiveFolder = computed(() => archivePath.value.at(-1))
const rootLabel = computed(() => t(work.value
  ? (workLocation.value === 'sharepoint' ? 'purchase_cloud.microsoft.library_root' : 'purchase_cloud.microsoft.work_root')
  : 'purchase_cloud.microsoft.root'))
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
  configuring.value = false
  archive.value = connected.value && Boolean(current.value.config?.archive)
  since.value = connected.value ? current.value.config?.import_since ?? '' : ''
  const savedBusiness = account.value === 'business' && connected.value ? current.value.config : null
  workLocation.value = savedBusiness?.microsoft_work_library ? 'sharepoint' : 'onedrive'
  choosingLibrary.value = false
  siteSearch.value = ''
  activeSiteSearch.value = ''
  sites.value = []
  libraries.value = []
  siteCursor.value = null
  libraryCursor.value = null
  selectedSite.value = ''
  selectedLibrary.value = ''
  businessFolders.drive_id = savedBusiness?.drive_id ?? ''
  businessFolders.folder = savedBusiness?.folder ?? ''
  businessFolders.archive_folder = savedBusiness?.archive ?? ''
  login.value = null
  consentFallback.value = null
  authenticated.value = false
  target.value = null
  inputPath.value = []
  archivePath.value = []
  error.value = ''
  notice.value = ''
}

watch(account, reset, { immediate: true })
onMounted(() => void run(async () => { options.value = await cloudApi.microsoftOptions() }))

function editConnection() {
  reset()
  configuring.value = true
}

function startLogin() {
  void run(async () => {
    login.value = await cloudApi.microsoft<PurchaseCloudOneDriveLogin>(work.value
      ? { command: 'work_start', archive: archive.value, discover: workLocation.value === 'sharepoint' }
      : { command: 'personal_start', archive: archive.value })
    authenticated.value = false
    target.value = null
    inputPath.value = []
    archivePath.value = []
  })
}

function finishLogin() {
  const session = login.value?.session
  if (!session) return
  void run(async () => {
    const result = await cloudApi.microsoft<{ pending: boolean; choose_library?: boolean }>({ command: work.value ? 'work_poll' : 'personal_poll', session })
    if (result.pending) {
      notice.value = t('purchase_cloud.onedrive_pending')
    } else if (result.choose_library) {
      choosingLibrary.value = true
      await loadWorkLocations(session, null, false)
    } else {
      authenticated.value = true
      target.value = 'input'
    }
  })
}

async function loadWorkLocations(session: string, site: string | null, more: boolean) {
  const list = site ? libraries : sites
  const cursor = site ? libraryCursor : siteCursor
  const result = await cloudApi.microsoft<{ items: MicrosoftCloudFolder[]; next: string | null }>({
    command: 'work_locations', session, site, search: site ? null : activeSiteSearch.value || null,
    cursor: more ? cursor.value : null,
  })
  list.value = more ? [...list.value, ...result.items] : result.items
  cursor.value = result.next
}

function searchSites(more = false) {
  if (!login.value) return
  const session = login.value.session
  if (!more) {
    activeSiteSearch.value = siteSearch.value
    selectedSite.value = ''
    selectedLibrary.value = ''
    libraries.value = []
    libraryCursor.value = null
  }
  void run(() => loadWorkLocations(session, null, more))
}

function listLibraries(more = false) {
  if (!login.value) return
  const session = login.value.session
  const site = selectedSite.value
  if (!more) {
    selectedLibrary.value = ''
    libraries.value = []
    libraryCursor.value = null
  }
  if (site) void run(() => loadWorkLocations(session, site, more))
}

function chooseWorkLibrary() {
  if (!login.value || !selectedLibrary.value) return
  const session = login.value.session
  void run(async () => {
    await cloudApi.microsoft({ command: 'work_choose_library', session, library: selectedLibrary.value })
    choosingLibrary.value = false
    authenticated.value = true
    target.value = 'input'
  })
}

function listFolders(parent: string | null, cursor: string | null) {
  const session = login.value?.session
  if (!session) throw new Error(t('purchase_cloud.microsoft.personal_unavailable'))
  return cloudApi.microsoft<{ folders: MicrosoftCloudFolder[]; next: string | null }>({
    command: work.value ? 'work_folders' : 'personal_folders', session, parent, cursor,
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
  return [rootLabel.value, ...path.map(folder => folder.name)].join(' / ')
}

function saveLogin() {
  const session = login.value?.session
  const folder = inputFolder.value?.id
  if (!session || !folder) return
  const selectedProvider = provider.value
  void run(async () => {
    const result = await cloudApi.microsoft<PurchaseCloudSettings>({
      command: selectedProvider === 'sharepoint' ? 'work_save' : 'personal_save', session, folder,
      archive: archiveFolder.value?.id ?? '', since: since.value || null,
    })
    if (!active) return
    emit('changed', selectedProvider, result)
    await nextTick()
    reset()
    notice.value = t('purchase_cloud.verified')
  })
}

function saveBusiness() {
  void run(async () => {
    const revision = current.value.revision
    const importSince = since.value || null
    const result = await cloudApi.microsoft<PurchaseCloudSettings>(options.value?.business?.local_folder_setup
      ? { command: 'business_save_local', revision, since: importSince, ...businessFolders }
      : { command: 'business_save', revision, since: importSince, archive: archive.value })
    if (!active) return
    emit('changed', 'sharepoint', result)
    await nextTick()
    reset()
    notice.value = t('purchase_cloud.verified')
  })
}

function openBusinessConsent() {
  void run(async () => {
    const tab = window.open('', '_blank')
    if (tab) tab.opener = null
    try {
      const { url } = await cloudApi.microsoft<{ url: string }>({ command: 'business_consent' })
      if (!active) {
        tab?.close()
        return
      }
      if (tab && !tab.closed) tab.location.replace(url)
      else consentFallback.value = url
    } catch (error) {
      tab?.close()
      throw error
    }
  })
}

function verify() {
  const revision = current.value.revision
  const selectedProvider = provider.value
  if (!revision) return
  void run(async () => {
    const result = await cloudApi.verify(revision)
    if (!active) return
    emit('changed', selectedProvider, result)
    notice.value = t('purchase_cloud.verified')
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
    await nextTick()
    reset()
    notice.value = t('purchase_cloud.deleted', { service: t('purchase_cloud.microsoft.label') })
  })
}
</script>

<template>
  <div class="max-w-4xl space-y-4">
    <label class="block max-w-sm space-y-1 text-sm font-medium">
      <span>{{ t('purchase_cloud.microsoft.account') }}</span>
      <select v-model="account" :class="inputClass" :disabled="busy">
        <option value="personal">{{ t('purchase_cloud.microsoft.personal') }}</option>
        <option value="business">{{ t('purchase_cloud.microsoft.business') }}</option>
      </select>
    </label>

    <CloudConnectionOverview v-if="connected" :state="current" :portal="portal" @changed="state => emit('changed', provider, state)">
      <button v-if="current.verified_at" type="button" :disabled="busy" :class="btnOutline('neutral')" @click="toggle">
        <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="current.enabled ? ICONS.pause : ICONS.play" /></svg>
        {{ t(current.enabled ? 'purchase_cloud.pause' : current.paused ? 'purchase_cloud.resume' : 'purchase_cloud.start') }}
      </button>
      <button v-if="!configuring" type="button" :disabled="busy" :class="btnOutline('neutral')" @click="verify">
        <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.checkCircle" /></svg>
        {{ t('purchase_cloud.verify') }}
      </button>
      <button v-if="!configuring && (loginAvailable || (work && options?.business))"
        type="button" :disabled="busy" :class="btnOutline('neutral')" @click="editConnection">
        <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
        {{ t('purchase_cloud.edit_connection') }}
      </button>
      <button type="button" :disabled="busy" :class="btnOutline('danger')" @click="confirmDelete = true">
        <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
        {{ t('purchase_cloud.delete') }}
      </button>
    </CloudConnectionOverview>

    <fieldset v-if="!connected || configuring" :disabled="busy" class="space-y-4 rounded-lg border border-neutral-200 bg-surface p-4 sm:p-5">
      <label v-if="account === 'personal' || loginAvailable || options?.business?.folders_configured || options?.business?.local_folder_setup"
        class="block max-w-sm space-y-1 text-sm font-medium">
        <span>{{ t('purchase_cloud.since') }}</span>
        <input v-model="since" type="date" :class="inputClass">
      </label>

      <p v-if="current.revision" class="text-sm text-neutral-600">
        {{ t('purchase_cloud.microsoft.replace') }}
      </p>
      <template v-if="loginAvailable">
        <label v-if="work && !login" class="block max-w-sm space-y-1 text-sm font-medium">
          <span>{{ t('purchase_cloud.microsoft.work_location') }}</span>
          <select v-model="workLocation" :class="inputClass">
            <option value="onedrive">{{ t('purchase_cloud.microsoft.work_root') }}</option>
            <option value="sharepoint">SharePoint</option>
          </select>
        </label>
        <label class="flex items-start gap-2 text-sm">
          <input v-model="archive" type="checkbox" :disabled="login !== null">
          {{ t('purchase_cloud.microsoft.move') }}
        </label>
        <p v-if="work && workLocation === 'sharepoint' && !login" class="text-sm text-neutral-600">
          {{ t(archive ? 'purchase_cloud.microsoft.library_write_consent' : 'purchase_cloud.microsoft.library_read_consent') }}
        </p>
        <p v-else-if="archive" class="text-sm text-neutral-600">{{ t('purchase_cloud.microsoft.write_consent') }}</p>
        <div v-if="!login && !authenticated" class="flex flex-wrap gap-2">
          <button type="button" :class="btnFilled('primary')" @click="startLogin">
            <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.link" /></svg>
            {{ t(work ? 'purchase_cloud.microsoft.work_sign_in' : connected ? 'purchase_cloud.onedrive_reconnect' : 'purchase_cloud.onedrive_connect') }}
          </button>
          <button v-if="configuring" type="button" :class="btnOutline('neutral')" @click="reset">
            <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
            {{ t('common.cancel') }}
          </button>
        </div>
        <div v-if="login && !authenticated && !choosingLibrary" class="space-y-2 rounded-lg border border-primary-200 bg-primary-50 p-3 text-sm">
          <p>{{ t('purchase_cloud.onedrive_instructions') }} <strong>{{ login.user_code }}</strong></p>
          <div class="flex flex-wrap gap-2">
            <a :href="login.verification_url" target="_blank" rel="noopener noreferrer" :class="btnOutline('primary')">
              {{ t('purchase_cloud.onedrive_open') }}
            </a>
            <button type="button" :class="btnOutline('primary')" @click="finishLogin">
              {{ t('purchase_cloud.onedrive_finish') }}
            </button>
            <button type="button" :class="btnOutline('neutral')" @click="reset">{{ t('common.cancel') }}</button>
          </div>
        </div>
        <div v-if="choosingLibrary" class="space-y-3">
          <form class="flex flex-wrap items-end gap-2" @submit.prevent="searchSites()">
            <label class="w-full max-w-sm space-y-1 text-sm font-medium">
              <span>{{ t('purchase_cloud.microsoft.site_search') }}</span>
              <input v-model.trim="siteSearch" type="search" maxlength="100" :class="inputClass">
            </label>
            <button type="submit" :class="btnOutline('neutral')">{{ t('purchase_cloud.microsoft.search_sites') }}</button>
          </form>
          <label class="block max-w-sm space-y-1 text-sm font-medium">
            <span>{{ t('purchase_cloud.microsoft.site') }}</span>
            <select v-model="selectedSite" :class="inputClass" @change="listLibraries()">
              <option value="">{{ t('purchase_cloud.microsoft.choose_site') }}</option>
              <option v-for="site in sites" :key="site.id" :value="site.id">{{ site.name }}</option>
            </select>
          </label>
          <button v-if="siteCursor" type="button" :class="btnOutline('neutral')" @click="searchSites(true)">{{ t('purchase_cloud.microsoft.more_folders') }}</button>
          <label v-if="selectedSite" class="block max-w-sm space-y-1 text-sm font-medium">
            <span>{{ t('purchase_cloud.microsoft.library_root') }}</span>
            <select v-model="selectedLibrary" :class="inputClass">
              <option value="">{{ t('purchase_cloud.microsoft.choose_library') }}</option>
              <option v-for="library in libraries" :key="library.id" :value="library.id">{{ library.name }}</option>
            </select>
          </label>
          <button v-if="libraryCursor" type="button" :class="btnOutline('neutral')" @click="listLibraries(true)">{{ t('purchase_cloud.microsoft.more_folders') }}</button>
          <div class="flex flex-wrap gap-2">
            <button type="button" :disabled="!selectedLibrary" :class="btnFilled('primary')" @click="chooseWorkLibrary">
              {{ t('purchase_cloud.microsoft.choose_input') }}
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
              @click="saveLogin">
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

      <details v-if="work && options?.business && !login" :open="!loginAvailable" class="rounded-md border border-neutral-200 p-3">
        <summary class="cursor-pointer text-sm font-medium text-neutral-700">{{ t('purchase_cloud.microsoft.admin_setup') }}</summary>
        <div class="mt-3 space-y-3">
        <div v-if="options.business.local_folder_setup" class="space-y-3">
          <p class="text-sm text-neutral-600">{{ t('purchase_cloud.microsoft.business_folder_ids_help') }}</p>
          <div class="grid gap-3 sm:grid-cols-2">
            <label class="space-y-1 text-sm font-medium">
              <span>{{ t('purchase_cloud.library_id') }}</span>
              <input v-model.trim="businessFolders.drive_id" type="text" maxlength="255" :class="inputClass">
            </label>
            <label class="space-y-1 text-sm font-medium">
              <span>{{ t('purchase_cloud.microsoft.business_input_id') }}</span>
              <input v-model.trim="businessFolders.folder" type="text" maxlength="255" :class="inputClass">
            </label>
            <label class="space-y-1 text-sm font-medium">
              <span>{{ t('purchase_cloud.microsoft.business_archive_id') }}</span>
              <input v-model.trim="businessFolders.archive_folder" type="text" maxlength="255" :class="inputClass">
            </label>
          </div>
        </div>
        <label v-else-if="options.business.archive_available" class="flex items-start gap-2 text-sm">
          <input v-model="archive" type="checkbox">
          {{ t('purchase_cloud.microsoft.move') }}
        </label>
        <p v-if="businessConsentReturned" role="status" class="text-sm text-neutral-700">
          {{ t('purchase_cloud.microsoft.consent_returned') }}
        </p>
        <p v-else class="text-sm text-neutral-600">{{ t('purchase_cloud.microsoft.business_help') }}</p>
        <p v-if="!options.business.folders_configured && !options.business.local_folder_setup" class="text-sm text-neutral-600">
          {{ t(businessConsentReturned ? 'purchase_cloud.microsoft.consent_requires_folder' : 'purchase_cloud.microsoft.business_unavailable') }}
        </p>
        <div class="flex flex-wrap gap-2">
          <a v-if="consentFallback" :href="consentFallback" target="_blank" rel="noopener noreferrer" :class="btnOutline('neutral')">
            {{ t('purchase_cloud.microsoft.open_consent') }}
          </a>
          <button v-else-if="!businessConsentReturned || error" type="button" :class="btnOutline('neutral')" @click="openBusinessConsent">
            {{ t(businessConsentReturned ? 'purchase_cloud.microsoft.retry_consent' : 'purchase_cloud.microsoft.open_consent') }}
          </button>
          <button v-if="options.business.folders_configured || options.business.local_folder_setup" type="button" :class="btnFilled('primary')"
            :disabled="options.business.local_folder_setup && (!businessFolders.drive_id || !businessFolders.folder)" @click="saveBusiness">
            {{ t('purchase_cloud.microsoft.save_business') }}
          </button>
          <button v-if="configuring" type="button" :class="btnOutline('neutral')" @click="reset">
            <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
            {{ t('common.cancel') }}
          </button>
        </div>
        </div>
      </details>

      <p v-if="options && !loginAvailable && !(work && options.business)" class="text-sm text-neutral-600">
        {{ t(account === 'business' ? 'purchase_cloud.microsoft.business_unavailable' : 'purchase_cloud.microsoft.personal_unavailable') }}
      </p>
    </fieldset>

    <p v-if="notice" role="status" class="text-sm text-neutral-800">{{ notice }}</p>
    <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>
    <MicrosoftFolderPicker v-if="target" :kind="target"
    :root-label="rootLabel"
      :initial-path="target === 'input' ? inputPath : archivePath.length ? archivePath : inputPath"
      :excluded-folder-id="target === 'input' ? archiveFolder?.id : inputFolder?.id"
      :load-folders="listFolders" @close="closePicker" @select="choose" />
    <ConfirmDialog v-if="confirmDelete"
      :title="t('purchase_cloud.delete_title', { service: t('purchase_cloud.microsoft.label') })"
      :message="t('purchase_cloud.delete_confirm')" :confirm-label="t('purchase_cloud.delete')" variant="danger"
      @confirm="remove" @cancel="confirmDelete = false" />
  </div>
</template>
