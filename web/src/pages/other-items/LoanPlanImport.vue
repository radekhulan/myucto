<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { documentsApi, type DocItem } from '@/api/documents'
import { apiErrorMessage } from '@/api/errors'
import { otherItemLoanPlansApi, type LoanPlanImportResult } from '@/api/otherItemLoanPlans'
import { documentPreviewKind } from '@/components/documents/textPreview'
import Modal from '@/components/ui/Modal.vue'
import { btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formInput } from '@/components/ui/formStyles'
import { formatMoney } from '@/composables/useFormat'
import { useDemoMode } from '@/composables/useDemoMode'
import { useToast } from '@/composables/useToast'
const MAX_LOAN_PLAN_CSV_BYTES = 2 * 1024 * 1024

const emit = defineEmits<{ close: []; imported: [] }>()
const { t } = useI18n()
const toast = useToast()
const { blockDemoMutation } = useDemoMode()
const query = ref('')
const documents = ref<DocItem[] | null>(null)
const document = ref<DocItem | null>(null)
const preview = ref<LoanPlanImportResult | null>(null)
const busy = ref(false)
const error = ref('')

function close() {
  if (!busy.value) emit('close')
}

async function search() {
  const term = query.value.trim()
  if (term.length < 2) return
  busy.value = true
  error.value = ''
  try {
    documents.value = (await documentsApi.search(term)).filter(doc =>
      doc.scope !== 'user' && documentPreviewKind(doc) === 'csv' && doc.size_bytes <= MAX_LOAN_PLAN_CSV_BYTES)
  } catch (reason) {
    error.value = apiErrorMessage(reason, t('common.error'))
  } finally {
    busy.value = false
  }
}

async function prepare(source: DocItem) {
  document.value = source
  preview.value = null
  error.value = ''
  busy.value = true
  try {
    preview.value = await otherItemLoanPlansApi.import(source.id, true)
  } catch (reason) {
    error.value = apiErrorMessage(reason, t('common.error'))
  } finally {
    busy.value = false
  }
}

async function save() {
  if (!document.value || !preview.value || preview.value.conflicts.length || busy.value || blockDemoMutation()) return
  busy.value = true
  error.value = ''
  try {
    const result = await otherItemLoanPlansApi.import(document.value.id, false)
    toast.success(t('other_items.loan_plan.imported', { count: result.inserted_rows }))
    emit('imported')
  } catch (reason) {
    error.value = apiErrorMessage(reason, t('common.error'))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Modal :title="t('other_items.loan_plan.import')" @close="close">
    <div class="space-y-4">
      <p class="text-sm text-neutral-700">{{ t('other_items.loan_plan.import_hint') }}</p>
      <form class="flex flex-wrap items-end gap-2" @submit.prevent="search">
        <label class="min-w-48 flex-1 text-sm font-medium">
          {{ t('other_items.loan_plan.find_source') }}
          <input v-model="query" :class="[formInput, 'mt-1 block w-full']" :disabled="busy" type="search" minlength="2" />
        </label>
        <button type="submit" :class="btnOutline('neutral')" :disabled="busy || query.trim().length < 2">
          {{ t('common.search') }}
        </button>
      </form>

      <ul v-if="documents?.length" class="max-h-44 divide-y divide-neutral-200 overflow-auto rounded-md border border-neutral-200">
        <li v-for="source in documents" :key="source.id">
          <button type="button" class="block w-full px-3 py-2 text-left text-sm hover:bg-neutral-50 disabled:opacity-60"
            :class="source.id === document?.id ? 'bg-primary-50 text-primary-800' : ''" :disabled="busy" @click="prepare(source)">
            {{ source.title }}
          </button>
        </li>
      </ul>
      <p v-else-if="documents" class="text-sm text-neutral-600">{{ t('other_items.loan_plan.no_sources') }}</p>
      <p v-if="busy" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
      <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>
      <div v-if="preview" class="space-y-2 border-t border-neutral-200 pt-3 text-sm" aria-live="polite">
        <p>{{ t('other_items.loan_plan.preview_counts', {
          inserted: preview.inserted_rows, duplicates: preview.duplicate_rows, unknown: preview.unknown_rows, estimates: preview.estimate_rows,
        }) }}</p>
        <ul class="space-y-1">
          <li v-for="plan in preview.plans" :key="plan.loan_reference">
            {{ plan.loan_reference }} · {{ plan.known_amount === null ? t('other_items.loan_plan.unknown') : formatMoney(plan.known_amount, 'EUR') }}
          </li>
        </ul>
        <p v-if="preview.conflicts.length" role="alert" class="text-danger-700">
          {{ t('other_items.loan_plan.conflicts', { count: preview.conflicts.length }) }}
        </p>
        <ul v-if="preview.conflicts.length" class="text-danger-700">
          <li v-for="conflict in preview.conflicts.slice(0, 10)" :key="JSON.stringify(conflict)">
            {{ conflict.loan_reference }}<template v-if="conflict.component"> · {{ conflict.due_on }} · {{ t(`other_items.loan_plan.${conflict.component}`) }}</template>
            · {{ t(`other_items.loan_plan.conflict_${conflict.reason}`) }}
          </li>
        </ul>
      </div>
    </div>

    <template #footer>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" :class="btnOutline('neutral')" :disabled="busy" @click="close">{{ t('common.cancel') }}</button>
        <button type="button" :class="btnFilled('primary')" :disabled="busy || !preview?.inserted_rows || !!preview.conflicts.length" @click="save">
          {{ t('other_items.loan_plan.save_drafts') }}
        </button>
      </div>
    </template>
  </Modal>
</template>
