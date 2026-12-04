<script setup lang="ts">
import { computed, onActivated, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { isAxiosError } from 'axios'
import {
  clientDocumentCollectionPath, clientDocumentCollectionsApi as collectionsApi,
  type CollectionItemState, type DocumentCollection, type DocumentCollectionItem,
  type DocumentCollectionSettings, type DocumentCollectionSummary,
} from '@/api/clientDocumentCollections'
import { portalPurchaseInvoiceSubmissionsApi, purchaseInvoiceSubmissionsApi, type PurchaseInvoiceSubmission } from '@/api/purchaseInvoiceSubmissions'
import { ICONS, btnFilled, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import { formatDate } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { appIsoDate } from '@/utils/date'

const { t } = useI18n()
const route = useRoute()
const auth = useAuthStore()
const supplier = useSupplierStore()
const toast = useToast()
const periods = ref<DocumentCollectionSummary[]>([])
const detail = ref<DocumentCollection | null>(null)
const settings = ref<DocumentCollectionSettings | null>(null)
const draft = ref<DocumentCollectionSettings | null>(null)
const busy = ref(false)
const loading = ref(false)
const more = ref(false)
const listError = ref('')
const detailError = ref('')
const confirmNoDocuments = ref(false)
const linkItem = ref<number | null>(null)
const linkId = ref<number | null>(null)
const candidates = ref<PurchaseInvoiceSubmission[]>([])
let listRequest = 0
let detailRequest = 0

const canReview = computed(() => auth.canWrite('documents.requests'))
const canSubmit = computed(() => auth.canWrite('documents.submit'))
const canReadQueue = computed(() => auth.canRead('documents.inbox'))
const selection = computed(() => {
  const value = typeof route.query.period === 'string' ? Number(route.query.period) : 0
  return Number.isSafeInteger(value) && value > 0 ? value : null
})
const activeId = computed(() => selection.value ?? periods.value[0]?.id ?? null)
const missing = computed(() => detail.value?.items.filter(item => itemState(item) === 'missing').length ?? 0)
const hasProvided = computed(() => detail.value?.items.some(item => itemState(item) === 'provided') ?? false)
const submittedWithoutDocuments = computed(() => detail.value?.state !== 'pending' && detail.value?.no_documents)
const canEditItems = computed(() => canSubmit.value && detail.value?.state === 'pending')

function itemState(item: DocumentCollectionItem): CollectionItemState {
  return item.uploads.some(upload => usableSubmission(upload.status)) ? 'provided' : item.state
}

function usableSubmission(status: PurchaseInvoiceSubmission['status']): boolean {
  return status === 'submitted' || status === 'processing' || status === 'processed'
}

function errorMessage(error: unknown): string {
  const code = isAxiosError(error) ? error.response?.data?.error?.code : null
  const key = `document_collections.errors.${code}`
  if (typeof code === 'string' && ['collection_missing_items', 'collection_documents_present', 'collection_state_changed'].includes(code)) {
    return t(key)
  }
  return isAxiosError(error) ? error.response?.data?.error?.message || t('common.error') : t('common.error')
}

function periodLabel(period: DocumentCollectionSummary): string {
  return `${formatDate(period.period_start)} – ${formatDate(period.period_end)}`
}

function startSettings() {
  draft.value = settings.value ? { ...settings.value, checklist: [...settings.value.checklist] }
    : { enabled: true, cadence_months: 1, due_day: 10, checklist: [t('document_collections.example_item')], reminders_enabled: false }
}

async function load(before?: string) {
  const requestId = ++listRequest
  loading.value = true
  listError.value = ''
  try {
    const result = await collectionsApi.list(before)
    if (requestId !== listRequest) return
    periods.value = before ? [...periods.value, ...result.items] : result.items
    settings.value = result.settings
    more.value = result.items.length === 25
  } catch (error) {
    if (requestId === listRequest) listError.value = errorMessage(error)
  } finally {
    if (requestId === listRequest) loading.value = false
  }
}

async function loadDetail(id: number | null) {
  const requestId = ++detailRequest
  detail.value = null
  detailError.value = ''
  linkItem.value = null
  if (id === null) return
  try {
    const result = await collectionsApi.get(id)
    if (requestId === detailRequest) detail.value = result
  } catch (error) {
    if (requestId === detailRequest) detailError.value = errorMessage(error)
  }
}

async function save() {
  if (draft.value === null || busy.value) return
  busy.value = true
  const companyId = supplier.currentSupplierId
  try {
    await collectionsApi.save({ ...draft.value, checklist: draft.value.checklist.map(item => item.trim()) })
    if (companyId !== supplier.currentSupplierId) return
    draft.value = null
    await load()
  } catch (error) {
    if (companyId === supplier.currentSupplierId) toast.error(errorMessage(error))
  } finally {
    busy.value = false
  }
}

async function update(run: (id: number) => Promise<DocumentCollection>) {
  const selected = detail.value
  if (!selected || busy.value) return
  busy.value = true
  const companyId = supplier.currentSupplierId
  try {
    const changed = await run(selected.id)
    if (companyId !== supplier.currentSupplierId) return
    if (activeId.value === changed.id) detail.value = changed
    const index = periods.value.findIndex(period => period.id === changed.id)
    if (index >= 0) periods.value[index] = changed
  } catch (error) {
    if (companyId === supplier.currentSupplierId) toast.error(errorMessage(error))
  } finally {
    busy.value = false
  }
}

function setItem(item: DocumentCollectionItem, state: CollectionItemState) {
  return update(id => collectionsApi.setItem(id, item.id, { state }))
}

function upload(item: DocumentCollectionItem, event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (file) void update(id => collectionsApi.upload(id, item.id, file))
}

async function openLink(item: DocumentCollectionItem) {
  linkId.value = null
  linkItem.value = item.id
  candidates.value = []
  const companyId = supplier.currentSupplierId
  const periodId = activeId.value
  try {
    const result = await portalPurchaseInvoiceSubmissionsApi.list()
    if (companyId !== supplier.currentSupplierId || periodId !== activeId.value || linkItem.value !== item.id) return
    candidates.value = result.items.filter(entry => usableSubmission(entry.status) && !item.uploads.some(upload => upload.id === entry.id))
  } catch (error) {
    if (companyId === supplier.currentSupplierId && periodId === activeId.value) toast.error(errorMessage(error))
  }
}

function attachExisting(item: DocumentCollectionItem) {
  const id = linkId.value
  linkItem.value = null
  if (id !== null) void update(period => collectionsApi.setItem(period, item.id, { submission_id: id }))
}

function unlink(item: DocumentCollectionItem, submission: number) {
  return update(id => collectionsApi.unlink(id, item.id, submission))
}

function handoff() {
  return update(id => collectionsApi.submit(id, false))
}

function review(received: boolean) {
  return update(id => collectionsApi.review(id, received))
}

function submitNoDocuments() {
  confirmNoDocuments.value = false
  void update(id => collectionsApi.submit(id, true))
}

function overdue(period: DocumentCollectionSummary): boolean {
  return period.state === 'pending' && period.due_date < appIsoDate()
}

watch(() => supplier.currentSupplierId, () => {
  periods.value = []
  settings.value = null
  draft.value = null
  detail.value = null
  confirmNoDocuments.value = false
  if (supplier.currentSupplierId > 0) void load()
}, { immediate: true })
watch([activeId, () => supplier.currentSupplierId], ([id]) => {
  if (supplier.currentSupplierId > 0) void loadDetail(id)
}, { immediate: true })
onActivated(() => {
  if (supplier.currentSupplierId > 0 && !loading.value) void load()
  if (detail.value) void loadDetail(activeId.value)
})
</script>

<template>
  <div>
    <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold">{{ t('document_collections.title') }}</h1>
        <p class="mt-1 text-sm text-neutral-500">{{ t('document_collections.intro') }}</p>
      </div>
      <button v-if="canReview && !draft" :class="btnOutline('neutral')" type="button" @click="startSettings">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.edit" /></svg>
        {{ t('document_collections.settings') }}
      </button>
    </div>

    <form v-if="draft" class="mb-4 space-y-3 rounded-lg border border-neutral-200 bg-surface p-4" @submit.prevent="save">
      <h2 class="font-semibold">{{ t('document_collections.settings') }}</h2>
      <p class="text-sm text-neutral-500">{{ t('document_collections.settings_help') }}</p>
      <div class="flex flex-wrap items-end gap-3">
        <label class="inline-flex items-center gap-2 text-sm">
          <input v-model="draft.enabled" type="checkbox" class="accent-primary-600" />
          {{ t('document_collections.enabled') }}
        </label>
        <label class="grid gap-1 text-sm">
          {{ t('document_collections.frequency') }}
          <select v-model="draft.cadence_months" class="form-input w-full">
            <option :value="1">{{ t('document_collections.monthly') }}</option>
            <option :value="3">{{ t('document_collections.quarterly') }}</option>
          </select>
        </label>
        <label class="grid gap-1 text-sm">
          {{ t('document_collections.due_day') }}
          <input v-model.number="draft.due_day" type="number" class="form-input w-24" min="1" max="28" required />
        </label>
      </div>
      <fieldset class="space-y-2">
        <legend class="mb-1 text-sm font-medium">{{ t('document_collections.checklist') }}</legend>
        <div v-for="(_, index) in draft.checklist" :key="index" class="flex flex-wrap items-center gap-2">
          <input v-model="draft.checklist[index]" maxlength="160" required class="form-input min-w-0 flex-1"
                 :aria-label="t('document_collections.item_label', { number: index + 1 })" />
          <button v-if="draft.checklist.length > 1" :class="btnOutline('neutral')" type="button" @click="draft.checklist.splice(index, 1)">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>
            {{ t('common.remove') }}
          </button>
        </div>
        <button v-if="draft.checklist.length < 20" :class="btnOutline('neutral')" type="button" @click="draft.checklist.push('')">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.plus" /></svg>
          {{ t('document_collections.add_item') }}
        </button>
      </fieldset>
      <label class="inline-flex items-center gap-2 text-sm">
        <input v-model="draft.reminders_enabled" type="checkbox" class="accent-primary-600" />
        {{ t('document_collections.reminders') }}
      </label>
      <div class="flex flex-wrap gap-2">
        <button :class="btnFilled('primary')" type="submit" :disabled="busy">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ t('common.save') }}
        </button>
        <button :class="btnOutline('neutral')" type="button" :disabled="busy" @click="draft = null">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
      </div>
    </form>

    <p v-if="listError" class="text-sm text-danger-600" role="alert">{{ listError }}</p>
    <p v-else-if="loading && !periods.length" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <p v-else-if="!periods.length && !selection" class="rounded-lg border border-neutral-200 bg-surface p-4 text-sm text-neutral-500">
      {{ t('document_collections.empty') }}
    </p>

    <div v-if="periods.length || selection" class="grid items-start gap-4 lg:grid-cols-[minmax(14rem,1fr)_minmax(0,3fr)]">
      <div class="rounded-lg border border-neutral-200 bg-surface">
        <h2 class="px-4 pb-2 pt-3 font-semibold">{{ t('document_collections.periods') }}</h2>
        <ul class="max-h-96 divide-y divide-neutral-100 overflow-auto">
          <li v-for="period in periods" :key="period.id">
            <RouterLink :to="{ path: clientDocumentCollectionPath, query: { period: period.id } }"
                        :aria-current="activeId === period.id ? 'page' : undefined"
                        class="block px-4 py-2 text-sm hover:bg-neutral-50"
                        :class="activeId === period.id ? 'bg-primary-50 text-primary-800' : ''">
              <span class="font-medium">{{ periodLabel(period) }}</span>
              <span class="mt-1 block" :class="overdue(period) ? 'text-danger-600' : 'text-neutral-500'">
                {{ t(overdue(period) ? 'document_collections.overdue' : `document_collections.states.${period.state}`) }}
              </span>
            </RouterLink>
          </li>
        </ul>
        <button v-if="more" :class="btnOutline('neutral')" class="m-3" type="button" :disabled="loading"
                @click="load(periods.at(-1)?.period_start)">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.plus" /></svg>
          {{ t('document_collections.older') }}
        </button>
      </div>

      <p v-if="detailError" class="text-sm text-danger-600" role="alert">{{ detailError }}</p>
      <div v-else-if="detail" class="rounded-lg border border-neutral-200 bg-surface">
        <header class="flex flex-wrap justify-between gap-2 border-b border-neutral-200 p-4">
          <div>
            <h2 class="font-semibold">{{ periodLabel(detail) }}</h2>
            <p class="mt-1 text-sm" :class="overdue(detail) ? 'text-danger-600' : 'text-neutral-500'">
              {{ t('document_collections.due', { date: formatDate(detail.due_date) }) }}
            </p>
          </div>
          <span class="self-start rounded-full bg-neutral-100 px-2.5 py-1 text-xs font-medium text-neutral-700">
            {{ t(`document_collections.states.${detail.state}`) }}
          </span>
        </header>

        <p v-if="submittedWithoutDocuments" class="bg-neutral-50 p-4 text-sm">{{ t('document_collections.no_documents_recorded') }}</p>
        <ul v-else class="divide-y divide-neutral-100">
          <li v-for="item in detail.items" :key="item.id" class="space-y-2 px-4 py-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <h3 class="font-medium">{{ item.label }}</h3>
              <span class="text-xs font-medium" :class="itemState(item) === 'missing' ? 'text-warning-700' : 'text-neutral-600'">
                {{ t(`document_collections.item_states.${itemState(item)}`) }}
              </span>
            </div>
            <ul v-if="item.uploads.length" class="space-y-1">
              <li v-for="file in item.uploads" :key="file.id" class="flex flex-wrap items-center gap-2 text-sm">
                <a v-if="canReadQueue || canSubmit" class="break-all text-primary-700 hover:underline"
                   :href="canReadQueue ? purchaseInvoiceSubmissionsApi.downloadUrl(file.id) : portalPurchaseInvoiceSubmissionsApi.downloadUrl(file.id)">
                  {{ file.name }}
                </a>
                <span v-else class="break-all">{{ file.name }}</span>
                <span v-if="!usableSubmission(file.status)" class="text-xs text-warning-700">{{ t('document_collections.file_unavailable') }}</span>
                <button v-if="canEditItems" :class="btnOutlineSm('neutral')" type="button" :disabled="busy"
                        @click="unlink(item, file.id)">
                  <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>
                  {{ t('document_collections.unlink') }}
                </button>
              </li>
            </ul>
            <div v-if="canEditItems" class="flex flex-wrap items-center gap-2">
              <label :class="[btnOutlineSm('primary'), busy ? 'pointer-events-none opacity-50' : '']"
                     class="relative focus-within:ring-2 focus-within:ring-primary-500">
                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.upload" /></svg>
                {{ t('document_collections.attach_file') }}
                <input type="file" class="sr-only" :disabled="busy" accept=".pdf,.jpg,.jpeg,.png,.isdoc,.isdocx,.xml"
                       @change="upload(item, $event)" />
              </label>
              <button :class="btnOutlineSm('neutral')" type="button" :disabled="busy" @click="openLink(item)">
                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.inbox" /></svg>
                {{ t('document_collections.link_existing') }}
              </button>
              <label class="sr-only" :for="`collection-item-${item.id}`">{{ t('document_collections.item_state_label', { item: item.label }) }}</label>
              <select :id="`collection-item-${item.id}`" :value="item.state" class="form-input text-sm" :disabled="busy"
                      @change="setItem(item, ($event.target as HTMLSelectElement).value as CollectionItemState)">
                <option value="missing">{{ t('document_collections.no_manual_state') }}</option>
                <option value="provided">{{ t('document_collections.provided_elsewhere') }}</option>
                <option value="not_applicable">{{ t('document_collections.item_states.not_applicable') }}</option>
              </select>
            </div>
            <form v-if="canEditItems && linkItem === item.id" class="flex flex-wrap items-center gap-2" @submit.prevent="attachExisting(item)">
              <select v-model="linkId" class="form-input min-w-0 max-w-full" :aria-label="t('document_collections.link_existing')">
                <option :value="null" disabled>{{ t('document_collections.select_submission') }}</option>
                <option v-for="entry in candidates" :key="entry.id" :value="entry.id">{{ entry.original_name }}</option>
              </select>
              <button :class="btnFilled('primary')" type="submit" :disabled="linkId === null || busy">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>
                {{ t('document_collections.attach') }}
              </button>
              <button :class="btnOutline('neutral')" type="button" @click="linkItem = null">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>
                {{ t('common.cancel') }}
              </button>
            </form>
          </li>
        </ul>

        <div v-if="canEditItems || (canReview && detail.state !== 'pending')" class="border-t border-neutral-200 p-4">
          <div class="flex flex-wrap gap-2">
            <template v-if="canEditItems">
              <button :class="btnFilled('primary')" type="button" :disabled="busy || missing > 0"
                      @click="handoff">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.send" /></svg>
                {{ t('document_collections.submit') }}
              </button>
              <button v-if="!hasProvided" :class="btnOutline('neutral')" type="button" :disabled="busy" @click="confirmNoDocuments = true">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>
                {{ t('document_collections.no_documents') }}
              </button>
            </template>
            <template v-else>
              <button v-if="detail.state === 'submitted'" :class="btnFilled('success')" type="button" :disabled="busy"
                      @click="review(true)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>
                {{ t('document_collections.receive') }}
              </button>
              <button :class="btnOutline('warning')" type="button" :disabled="busy" @click="review(false)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.edit" /></svg>
                {{ t('document_collections.return') }}
              </button>
            </template>
          </div>
          <p v-if="canEditItems && missing > 0" class="mt-2 text-xs text-neutral-500">
            {{ t('document_collections.complete_remaining', { count: missing }) }}
          </p>
        </div>
      </div>
    </div>

    <ConfirmDialog v-if="confirmNoDocuments"
      :title="t('document_collections.no_documents')" :message="t('document_collections.confirm_no_documents')"
      :confirm-label="t('document_collections.no_documents')" variant="primary"
      @confirm="submitNoDocuments" @cancel="confirmNoDocuments = false" />
  </div>
</template>
