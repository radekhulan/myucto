<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { MicrosoftCloudFolder } from '@/api/purchaseCloudSettings'
import { apiErrorMessage } from '@/api/errors'
import Modal from '@/components/ui/Modal.vue'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'

const props = defineProps<{
  kind: 'input' | 'archive'
  initialPath?: MicrosoftCloudFolder[]
  excludedFolderId?: string
  rootLabel?: string
  loadFolders: (parent: string | null, cursor: string | null) => Promise<{ folders: MicrosoftCloudFolder[]; next: string | null }>
}>()
const emit = defineEmits<{ close: []; select: [path: MicrosoftCloudFolder[]] }>()
const { t, te } = useI18n()
const path = ref<MicrosoftCloudFolder[]>([])
const folders = ref<MicrosoftCloudFolder[]>([])
const cursor = ref<string | null>(null)
const loading = ref(false)
const failure = ref('')
const location = ref<HTMLElement | null>(null)
const list = ref<HTMLElement | null>(null)
const retryButton = ref<HTMLButtonElement | null>(null)
let retry: (() => void) | null = null

const current = computed(() => path.value.at(-1))
const conflicts = computed(() => current.value !== undefined && current.value.id === props.excludedFolderId)
const canSelect = computed(() => current.value !== undefined && !conflicts.value && !loading.value && !failure.value)
const title = computed(() => t(props.kind === 'input' ? 'purchase_cloud.microsoft.choose_input' : 'purchase_cloud.microsoft.choose_archive'))
const root = computed(() => props.rootLabel ?? t('purchase_cloud.microsoft.root'))

async function browse(destination: MicrosoftCloudFolder[], append = false) {
  if (loading.value) return
  const previousCount = folders.value.length
  loading.value = true
  failure.value = ''
  retry = null
  try {
    const result = await props.loadFolders(destination.at(-1)?.id ?? null, append ? cursor.value : null)
    path.value = destination
    folders.value = append ? [...folders.value, ...result.folders] : result.folders
    cursor.value = result.next
  } catch (caught) {
    const code = (caught as { response?: { data?: { error?: { code?: string } } } }).response?.data?.error?.code
    const key = code ? 'purchase_cloud.errors.' + code : ''
    failure.value = key && te(key) ? t(key) : apiErrorMessage(caught)
    retry = () => { void browse(destination, append) }
  } finally {
    loading.value = false
  }
  await nextTick()
  if (failure.value) retryButton.value?.focus()
  else if (append) list.value?.querySelectorAll<HTMLButtonElement>('button')[previousCount]?.focus()
  else location.value?.focus()
}

function selectCurrent() {
  if (canSelect.value) emit('select', path.value)
}

onMounted(() => {
  location.value?.focus()
  void browse(props.initialPath ?? [])
})
</script>

<template>
  <Modal :title="title" width-class="max-w-xl" @close="emit('close')">
    <div class="space-y-4 text-sm">
      <nav ref="location" tabindex="-1" :aria-label="t('purchase_cloud.microsoft.folder_path')"
        class="flex flex-wrap items-center gap-x-2 gap-y-1 rounded-lg bg-neutral-50 px-3 py-2 text-neutral-700 outline-none ring-1 ring-neutral-200">
        <button v-if="path.length" type="button" class="font-medium text-primary-700 hover:underline"
          :disabled="loading" @click="browse([])">{{ root }}</button>
        <span v-else aria-current="location" class="font-semibold">{{ root }}</span>
        <template v-for="(folder, index) in path" :key="folder.id">
          <svg class="size-3.5 shrink-0 text-neutral-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.chevronRight" />
          </svg>
          <button v-if="index < path.length - 1" type="button" class="min-w-0 wrap-anywhere text-left font-medium text-primary-700 hover:underline"
            :disabled="loading" @click="browse(path.slice(0, index + 1))">{{ folder.name }}</button>
          <span v-else aria-current="location" class="min-w-0 wrap-anywhere font-semibold">{{ folder.name }}</span>
        </template>
      </nav>

      <button v-if="path.length" type="button" :class="btnOutline('neutral')" :disabled="loading" @click="browse(path.slice(0, -1))">
        <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
        {{ t('purchase_cloud.microsoft.parent_folder') }}
      </button>

      <div v-if="failure" class="flex flex-wrap items-center gap-2">
        <p role="alert" class="text-danger-700">{{ failure }}</p>
        <button ref="retryButton" type="button" :class="btnOutline('neutral')" @click="retry?.()">
          <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.uturn" /></svg>
          {{ t('purchase_email.retry') }}
        </button>
      </div>

      <p v-if="folders.length && !loading" class="text-neutral-600">{{ t('purchase_cloud.microsoft.open_folder_hint') }}</p>
      <ul v-if="folders.length" ref="list" :aria-busy="loading" class="overflow-hidden rounded-lg border border-neutral-200 divide-y divide-neutral-200">
        <li v-for="folder in folders" :key="folder.id">
          <button type="button" class="flex min-h-11 w-full cursor-pointer items-center gap-3 px-3 py-2 text-left hover:bg-primary-50 focus-visible:bg-primary-50 focus-visible:outline-none disabled:cursor-wait"
            :disabled="loading" @click="browse([...path, folder])">
            <svg class="size-5 shrink-0 text-primary-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.folderOpen" /></svg>
            <span class="min-w-0 flex-1 wrap-anywhere font-medium">{{ folder.name }}</span>
            <svg class="size-4 shrink-0 text-neutral-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
          </button>
        </li>
      </ul>
      <p v-if="loading" role="status" class="text-neutral-600">{{ t('common.loading') }}</p>
      <p v-else-if="!failure && !folders.length && !cursor" class="rounded-lg border border-dashed border-neutral-200 px-4 py-5 text-center text-neutral-600">
        {{ t('purchase_cloud.microsoft.no_folders') }}
      </p>
      <button v-if="cursor && !failure" type="button" :class="btnOutline('neutral')" :disabled="loading" @click="browse(path, true)">
        <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevron" /></svg>
        {{ t('purchase_cloud.microsoft.more_folders') }}
      </button>
    </div>

    <template #footer>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <p v-if="conflicts" class="min-w-0 text-sm text-neutral-600">
          {{ t('purchase_cloud.microsoft.different_folders') }}
        </p>
        <div class="ml-auto flex flex-wrap justify-end gap-2">
          <button type="button" :class="btnOutline('neutral')" @click="emit('close')">
            <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
            {{ t('common.cancel') }}
          </button>
          <button type="button" :class="btnFilled('primary')" :disabled="!canSelect" @click="selectCurrent">
            <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
            {{ t('purchase_cloud.microsoft.choose_current') }}
          </button>
        </div>
      </div>
    </template>
  </Modal>
</template>
