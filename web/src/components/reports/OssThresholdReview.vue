<script setup lang="ts">
import { computed, onActivated, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import {
  reportsApi,
  type OssThresholdClassification, type OssThresholdItem, type OssThresholdItems, type OssThresholdItemStatus,
} from '@/api/reports'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { useAuthStore } from '@/stores/auth'
import CountrySelect from '@/components/ui/CountrySelect.vue'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Modal from '@/components/ui/Modal.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import { btnOutline, ICONS } from '@/components/ui/buttonStyles'

const props = defineProps<{ currentYear: number; previousYear: number }>()
const emit = defineEmits<{ saved: [] }>()
const { t, locale } = useI18n()
const auth = useAuthStore()
const canClassify = computed(() => auth.canWrite('reports'))
const CLASSIFICATIONS = ['distance_goods', 'tbe_service', 'excluded'] as const
const STATUSES = ['unclassified', 'classified', 'all'] as const
const year = ref(props.currentYear)
const status = ref<OssThresholdItemStatus>('unclassified')
const includeDomestic = ref(false)
const page = ref(1)
const result = ref<OssThresholdItems | null>(null)
const loading = ref(true)
const error = ref('')
const editing = ref<OssThresholdItem | null>(null)
const classification = ref<OssThresholdClassification | null>(null)
const destination = ref('')
const saving = ref(false)
const saveError = ref('')
const reloadRequired = ref(false)
let requestId = 0
let disposed = false

function classificationLabel(value: OssThresholdClassification | null) {
  return t(`reports.oss.threshold_review.classification_${value ?? 'unclassified'}`)
}

async function load() {
  const id = ++requestId
  loading.value = true
  error.value = ''
  result.value = null
  try {
    const response = await reportsApi.ossThresholdItems(year.value, page.value, status.value, includeDomestic.value)
    if (id !== requestId) return
    const lastPage = Math.max(1, Math.ceil(response.total / response.per_page))
    if (page.value > lastPage) {
      page.value = lastPage
      return
    }
    result.value = response
  } catch (e) {
    if (id === requestId) error.value = apiErrorMessage(e)
  } finally {
    if (id === requestId) loading.value = false
  }
}

watch(() => props.currentYear, value => { year.value = value })
watch([year, status, includeDomestic, page], ([nextYear, nextStatus, nextDomestic, nextPage], previous) => {
  if (nextPage > 1 && (nextYear !== previous[0] || nextStatus !== previous[1] || nextDomestic !== previous[2])) {
    page.value = 1
    return
  }
  void load()
}, { immediate: true })
let activatedOnce = false
onActivated(() => {
  if (activatedOnce) void load()
  activatedOnce = true
})
onBeforeUnmount(() => {
  ++requestId
  disposed = true
})

function openEdit(item: OssThresholdItem) {
  if (!canClassify.value) return
  editing.value = item
  classification.value = item.classification
  destination.value = item.destination_country ?? ''
  saveError.value = ''
  reloadRequired.value = false
}

function closeEdit() {
  if (!saving.value) editing.value = null
}

const needsDestination = computed(() => classification.value === 'distance_goods' || classification.value === 'tbe_service')
const additionalDestinations = computed(() => classification.value === 'distance_goods'
  ? [{ value: 'XI', label: t('reports.oss.threshold_review.northern_ireland'), secondary: 'XI' }]
  : [])
const validDestination = computed(() => !needsDestination.value
  || (/^[A-Z]{2}$/.test(destination.value) && destination.value !== 'CZ'
    && (destination.value !== 'XI' || classification.value === 'distance_goods')))
watch(classification, value => {
  if (value !== 'distance_goods' && destination.value === 'XI') destination.value = ''
})

async function save() {
  const item = editing.value
  if (!item || !canClassify.value || saving.value || !validDestination.value || reloadRequired.value) return
  saving.value = true
  saveError.value = ''
  try {
    await reportsApi.classifyOssThresholdItem(item.invoice_item_id, {
      classification: classification.value,
      destination_country: needsDestination.value ? destination.value : null,
      fingerprint: item.fingerprint,
    })
    if (disposed) return
    editing.value = null
    emit('saved')
    void load()
  } catch (e) {
    if (!disposed) {
      saveError.value = apiErrorMessage(e)
      reloadRequired.value = ['item_changed', 'not_found'].includes(apiErrorCode(e))
    }
  } finally {
    saving.value = false
  }
}

const dialogActions = computed<DialogAction[]>(() => [
  { key: 'cancel', label: t('common.cancel'), icon: 'x', disabled: saving.value, run: closeEdit },
  {
    key: 'refresh', label: t('common.refresh'), icon: 'cycle', tier: 'primary', show: reloadRequired.value,
    run: () => { closeEdit(); void load() },
  },
  {
    key: 'save', label: t('common.save'), icon: 'check', tier: 'primary', show: !reloadRequired.value,
    disabled: saving.value || !validDestination.value,
    loading: saving.value, run: save,
  },
])
</script>

<template>
  <section class="space-y-3">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 class="text-lg font-semibold">{{ t('reports.oss.threshold_review.title') }}</h2>
        <p class="mt-0.5 text-sm text-neutral-500">{{ t('reports.oss.threshold_review.scope') }}</p>
      </div>
      <div class="flex flex-wrap items-center gap-2 text-sm">
        <select v-model.number="year" :aria-label="t('reports.oss.threshold_review.year')"
          class="h-9 rounded-md border border-neutral-300 bg-surface px-2.5" data-test="oss-review-year">
          <option :value="currentYear">{{ currentYear }}</option>
          <option :value="previousYear">{{ previousYear }}</option>
        </select>
        <select v-model="status" :aria-label="t('reports.oss.threshold_review.status')"
          class="h-9 rounded-md border border-neutral-300 bg-surface px-2.5" data-test="oss-review-status">
          <option v-for="value in STATUSES" :key="value" :value="value">{{ t(`reports.oss.threshold_review.status_${value}`) }}</option>
        </select>
        <label class="inline-flex items-center gap-2">
          <input v-model="includeDomestic" type="checkbox" class="rounded border-neutral-300 text-primary-600">
          {{ t('reports.oss.threshold_review.include_domestic') }}
        </label>
      </div>
    </div>
    <div v-if="error" role="alert" class="flex flex-wrap items-center gap-3 rounded-md border border-danger-500/40 bg-danger-50 p-3 text-sm text-danger-700">
      <span>{{ error }}</span>
      <button type="button" :class="btnOutline('neutral')" @click="load">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
        {{ t('common.retry') }}
      </button>
    </div>
    <div v-else-if="loading" role="status" class="rounded-lg border border-neutral-200 bg-surface p-4 text-center text-sm text-neutral-500">
      {{ t('common.loading') }}…
    </div>
    <EmptyState v-else-if="result && !result.items.length" boxed accent="neutral" icon="doc" :title="t('reports.oss.threshold_review.empty')" />
    <div v-else-if="result" class="rounded-lg border border-neutral-200 bg-surface overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead class="bg-neutral-50 text-neutral-600">
            <tr>
              <th scope="col" class="px-3 py-2 font-medium">{{ t('reports.oss.threshold_review.document') }}</th>
              <th scope="col" class="px-3 py-2 font-medium">{{ t('reports.oss.threshold_review.item') }}</th>
              <th scope="col" class="px-3 py-2 font-medium">{{ t('reports.oss.threshold_review.billing_country') }}</th>
              <th scope="col" class="px-3 py-2 text-right font-medium">{{ t('reports.oss.total_base') }}</th>
              <th scope="col" class="px-3 py-2 font-medium">{{ t('reports.oss.threshold_review.classification') }}</th>
              <th v-if="canClassify" scope="col" class="px-3 py-2"><span class="sr-only">{{ t('reports.oss.threshold_review.edit') }}</span></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-200">
            <tr v-for="item in result.items" :key="item.invoice_item_id">
              <td class="px-3 py-2">
                <RouterLink v-if="auth.canRead('invoices')" :to="{ name: 'invoice-detail', params: { id: item.invoice_id } }"
                  class="text-primary-600 hover:underline">{{ item.document_number }}</RouterLink>
                <span v-else>{{ item.document_number }}</span>
                <p class="whitespace-nowrap text-xs text-neutral-500">{{ formatDate(item.tax_date) }}</p>
              </td>
              <td class="px-3 py-2">{{ item.description }}</td>
              <td class="px-3 py-2">{{ item.country }}</td>
              <td class="whitespace-nowrap px-3 py-2 text-right font-mono">{{ formatMoney(item.amount, item.currency, 2, locale) }}</td>
              <td class="px-3 py-2">
                {{ classificationLabel(item.classification) }}
                <span v-if="item.destination_country" class="text-neutral-500">({{ item.destination_country }})</span>
              </td>
              <td v-if="canClassify" class="px-3 py-2 text-right">
                <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" data-test="oss-review-edit" @click="openEdit(item)">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
                  {{ t('reports.oss.threshold_review.edit') }}
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <PaginationBar v-model:page="page" embedded :per-page="result.per_page" :total="result.total" />
    </div>

    <Modal v-if="editing" :title="t('reports.oss.threshold_review.edit')" width-class="max-w-lg" @close="closeEdit">
      <div class="space-y-3">
        <p class="text-sm text-neutral-600">{{ editing.document_number }} · {{ editing.description }}</p>
        <label class="block space-y-1 text-sm">
          <span class="font-medium">{{ t('reports.oss.threshold_review.classification') }}</span>
          <select v-model="classification" :disabled="saving" data-test="oss-review-classification"
            class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-2.5">
            <option :value="null">{{ classificationLabel(null) }}</option>
            <option v-for="value in CLASSIFICATIONS" :key="value" :value="value">{{ classificationLabel(value) }}</option>
          </select>
        </label>
        <div v-if="needsDestination" class="space-y-1 text-sm">
          <p class="font-medium">{{ t('reports.oss.threshold_review.destination') }}</p>
          <CountrySelect v-model="destination" eu-only required :disabled="saving" :additional-options="additionalDestinations" />
          <p class="text-xs text-neutral-500">{{ t('reports.oss.threshold_review.destination_hint', { country: editing.country }) }}</p>
        </div>
        <p v-if="saveError" role="alert" class="text-sm text-danger-700">{{ saveError }}</p>
      </div>
      <template #footer><DialogActions inline :actions="dialogActions" /></template>
    </Modal>
  </section>
</template>
