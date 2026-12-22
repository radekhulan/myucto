<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { purchaseManagedIntakeApi, type IntakeAttachmentKind, type IntakeCandidate, type IntakeEvidence } from '@/api/purchaseManagedIntake'
import { purchaseInvoiceSubmissionsApi } from '@/api/purchaseInvoiceSubmissions'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'
import { useDemoMode } from '@/composables/useDemoMode'
import { formatDateTime, formatUtcDateTime } from '@/composables/useFormat'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

const props = defineProps<{
  invoiceId?: number
  submissionId?: number
  candidates?: IntakeCandidate[]
  editable?: boolean
  allowLink?: boolean
}>()
const emit = defineEmits<{ change: [] }>()
const { t } = useI18n()
const auth = useAuthStore()
const supplier = useSupplierStore()
const { blockDemoMutation } = useDemoMode()
const rows = ref<IntakeEvidence[]>([])
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const candidate = ref<number | null>(null)
const kind = ref<IntakeAttachmentKind>('supporting')
let request = 0

const canView = computed(() => auth.canRead('documents.inbox'))
const canUpdate = computed(() => props.editable && !props.invoiceId && auth.canWrite('documents.inbox') && !rows.value[0]?.parent_id)
const available = computed(() => {
  const row = rows.value[0]
  if (!row) return []
  const choices = new Map<number, string>()
  for (const item of [...row.related, ...(props.candidates ?? [])]) {
    if (item.id !== row.submission_id && !row.attachments.some(attachment => attachment.id === item.id)) {
      choices.set(item.id, item.original_name)
    }
  }
  return [...choices].map(([value, label]) => ({ value, label }))
})

watch([() => props.submissionId, () => props.invoiceId, () => supplier.currentSupplierId, canView], async () => {
  const version = ++request
  rows.value = []
  error.value = ''
  candidate.value = null
  busy.value = false
  loading.value = false
  if (!canView.value || (!props.submissionId && !props.invoiceId)) return
  loading.value = true
  try {
    const evidence = props.submissionId ? [await purchaseManagedIntakeApi.evidence(props.submissionId)]
      : await purchaseManagedIntakeApi.invoiceEvidence(props.invoiceId!)
    if (version === request) rows.value = evidence
  } catch (e) {
    if (version === request && apiErrorCode(e) !== 'managed_intake_disabled') error.value = apiErrorMessage(e)
  } finally {
    if (version === request) loading.value = false
  }
}, { immediate: true })

async function changeAttachment(id: number, attachmentId: number, type: IntakeAttachmentKind | null) {
  if (!canUpdate.value || busy.value || blockDemoMutation()) return
  const version = request
  busy.value = true
  error.value = ''
  try {
    const row = await purchaseManagedIntakeApi.attachment(id, attachmentId, type)
    if (version !== request) return
    rows.value = [row]
    candidate.value = null
    emit('change')
  } catch (e) {
    if (version === request) error.value = apiErrorMessage(e)
  } finally {
    if (version === request) busy.value = false
  }
}

function extractionLabel(source: string): string {
  if (source.startsWith('ai')) return t('flow_setup.intake_origin_ai')
  if (source.includes('isdoc')) return t('flow_setup.intake_origin_isdoc')
  if (source === 'manual') return t('flow_setup.intake_origin_manual')
  if (source === 'pdf_split') return t('flow_setup.intake_origin_split')
  return t('flow_setup.intake_origin_other')
}
</script>

<template>
  <section v-if="canView && (rows.length || error || (loading && submissionId))" class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-3 text-sm">
    <h3 class="font-semibold">{{ t('flow_setup.intake_evidence') }}</h3>
    <p v-if="loading" role="status" class="text-neutral-500">{{ t('common.loading') }}</p>
    <p v-if="error" role="alert" class="text-danger-700">{{ error }}</p>
    <article v-for="row in rows" :key="row.submission_id" class="space-y-3">
      <div v-if="invoiceId || row.extraction_source || row.split_parent_id" class="flex flex-wrap gap-x-3 gap-y-1">
        <a v-if="invoiceId" class="font-medium text-primary-700 hover:underline" :href="purchaseInvoiceSubmissionsApi.downloadUrl(row.submission_id)">
          {{ row.original_name }}
        </a>
        <span v-if="row.extraction_source">{{ t('flow_setup.intake_origin', { source: extractionLabel(row.extraction_source) }) }}</span>
        <RouterLink v-if="row.split_parent_id" :to="{ name: 'purchase-invoice-submissions', query: { focus_doc: row.split_parent_id } }"
          class="text-primary-700 hover:underline">
          {{ t('flow_setup.intake_split_from', { pages: row.split_page_range || '?' }) }}
        </RouterLink>
      </div>
      <ul class="space-y-1">
        <li v-for="delivery in row.deliveries" :key="delivery.id" class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
          <span class="font-medium">{{ t(`flow_setup.intake_source_${delivery.source}`) }}</span>
          <span class="text-neutral-500">{{ formatUtcDateTime(delivery.received_at) }}</span>
          <span v-if="delivery.original_name !== row.original_name" class="break-all text-neutral-500">{{ delivery.original_name }}</span>
          <span v-if="delivery.duplicate" class="rounded-full bg-neutral-100 px-2 py-0.5 text-xs">{{ t('flow_setup.intake_repeat') }}</span>
        </li>
        <li v-if="!row.deliveries.length" class="text-neutral-600">
          {{ t(`flow_setup.intake_source_${row.submitted_via}`) }} · {{ formatDateTime(row.created_at) }}
        </li>
      </ul>
      <RouterLink v-if="row.parent_id" :to="{ name: 'purchase-invoice-submissions', query: { focus_doc: row.parent_id } }"
        class="block text-primary-700 hover:underline">
        {{ t('flow_setup.intake_parent') }}
      </RouterLink>
      <div v-if="row.attachments.length || canUpdate" class="space-y-2 border-t border-neutral-200 pt-2">
        <h4 class="font-medium">{{ t('flow_setup.intake_attachments') }}</h4>
        <ul v-if="row.attachments.length" class="space-y-1">
          <li v-for="item in row.attachments" :key="item.id" class="flex flex-wrap items-center justify-between gap-2">
            <div class="min-w-0">
              <a :href="purchaseInvoiceSubmissionsApi.downloadUrl(item.id)" class="break-all text-primary-700 hover:underline">{{ item.original_name }}</a>
              <span class="text-xs text-neutral-600"> · {{ t(`flow_setup.attachment_${item.kind}`) }}</span>
              <p v-if="item.warning" class="mt-1 rounded bg-warning-50 px-2 py-1 text-warning-800">{{ item.warning }}</p>
            </div>
            <button v-if="canUpdate" type="button" :class="btnOutlineSm('neutral')" :disabled="busy" @click="changeAttachment(row.submission_id, item.id, null)">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
              {{ t('flow_setup.intake_detach') }}
            </button>
          </li>
        </ul>
        <p v-else class="text-neutral-500">{{ t('flow_setup.intake_no_attachments') }}</p>
        <div v-if="canUpdate && allowLink && available.length" class="grid items-end gap-2 md:grid-cols-[minmax(0,1fr)_auto_auto]">
          <SearchableSelect v-model="candidate" :options="available" :placeholder="t('flow_setup.intake_choose_attachment')"
            :disabled="busy" :aria-label="t('flow_setup.intake_choose_attachment')" />
          <label class="grid gap-1 text-xs font-medium text-neutral-700">
            {{ t('flow_setup.intake_attachment_kind') }}
            <select v-model="kind" class="h-9 min-w-0 rounded-md border border-neutral-300 bg-surface px-2 text-sm" :disabled="busy">
              <option value="supporting">{{ t('flow_setup.attachment_supporting') }}</option>
              <option value="representation">{{ t('flow_setup.attachment_representation') }}</option>
            </select>
          </label>
          <button type="button" :class="[btnOutlineSm('primary'), 'justify-self-start']" :disabled="candidate == null || busy"
            @click="candidate != null && changeAttachment(row.submission_id, candidate, kind)">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
            {{ t('flow_setup.intake_attach') }}
          </button>
        </div>
      </div>
    </article>
  </section>
</template>
