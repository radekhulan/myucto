<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { PdfPagePlan } from '@/api/purchasePdfSplit'
import { normalizePdfPageRanges } from '@/utils/pdfPageRanges'
import Modal from '@/components/ui/Modal.vue'
import PdfFrame from '@/components/documents/PdfFrame.vue'
import { btnFilled, btnOutline } from '@/components/ui/buttonStyles'

const props = withDefaults(defineProps<{
  plan: PdfPagePlan | null
  loading: boolean
  error?: string
  fileName: string
  previewUrl?: string
  initialRanges?: string[]
  canSuggestWithAi?: boolean
  confirmationUnavailable?: string
}>(), { canSuggestWithAi: true })
const emit = defineEmits<{ close: []; confirm: [ranges: string[]]; suggest: [] }>()
const { t } = useI18n()
const rangesInputId = useId()
const rangesHintId = useId()
const rangesInput = ref('')
const edited = ref(false)
const showPreview = ref(false)
const ranges = computed(() => props.plan?.splittable
  ? normalizePdfPageRanges(rangesInput.value, props.plan.page_count)
  : null)
watch(() => props.plan, (plan, previous) => {
  rangesInput.value = ((previous ? undefined : props.initialRanges) ?? plan?.ranges ?? []).join(', ')
  edited.value = false
}, { immediate: true })
</script>

<template>
  <Modal :title="t('purchase_invoice.pdf_split.title')" @close="emit('close')">
    <div class="space-y-3">
      <p class="break-words text-sm font-medium">{{ fileName }}</p>
      <p v-if="loading" role="status" class="text-sm text-neutral-600">{{ t('purchase_invoice.pdf_split.planning') }}</p>
      <p v-if="error" role="alert" class="text-sm text-danger-600">{{ error }}</p>
      <p v-else-if="confirmationUnavailable" class="text-sm text-warning-700">{{ confirmationUnavailable }}</p>
      <template v-if="plan && !loading">
        <p v-if="!plan.splittable" class="text-sm text-neutral-600">
          {{ t(plan.page_count === 1 ? 'purchase_invoice.pdf_split.single_page' : 'purchase_invoice.pdf_split.unavailable') }}
        </p>
        <template v-else>
          <p class="text-sm text-neutral-600">{{ t('purchase_invoice.pdf_split.pages', { n: plan.page_count }) }}</p>
          <p v-if="plan.uncertain" class="rounded-md bg-warning-50 px-3 py-2 text-sm text-warning-700">
            {{ t('purchase_invoice.pdf_split.uncertain') }}
          </p>
          <div class="flex flex-wrap gap-2">
            <button v-if="previewUrl" type="button" :class="btnOutline('neutral')" :aria-expanded="showPreview" @click="showPreview = !showPreview">
              {{ t(showPreview ? 'common.preview_side_hide' : 'purchase_invoice.pdf_split.preview') }}
            </button>
            <button v-if="plan.uncertain && canSuggestWithAi" type="button" :class="btnOutline('primary')" data-testid="pdf-split-suggest"
              @click="emit('suggest')">
              {{ t('purchase_invoice.pdf_split.suggest_ai') }}
            </button>
          </div>
          <PdfFrame v-if="previewUrl && showPreview" :src="previewUrl" :title="fileName"
            class="block h-[40dvh] min-h-48 w-full rounded-md border border-neutral-200" />
          <div>
            <label :for="rangesInputId" class="block text-sm font-medium">{{ t('purchase_invoice.pdf_split.ranges') }}</label>
            <textarea :id="rangesInputId" v-model="rangesInput" :aria-describedby="rangesHintId" :aria-invalid="edited && !ranges"
              data-testid="pdf-split-ranges" rows="2" class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2"
              @input="edited = true" />
            <p :id="rangesHintId" :class="edited && !ranges ? 'text-danger-600' : 'text-neutral-600'" class="mt-1 text-sm">
              {{ t('purchase_invoice.pdf_split.ranges_hint') }}
            </p>
          </div>
        </template>
      </template>
    </div>
    <template #footer>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" :class="btnOutline('neutral')" @click="emit('close')">{{ t('common.cancel') }}</button>
        <button v-if="plan?.splittable" type="button" :class="btnFilled('primary')" :disabled="loading || !ranges || !!confirmationUnavailable"
          data-testid="pdf-split-confirm" @click="ranges && emit('confirm', ranges)">
          {{ t('purchase_invoice.pdf_split.confirm') }}
        </button>
      </div>
    </template>
  </Modal>
</template>
