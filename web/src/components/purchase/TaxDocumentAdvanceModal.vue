<script setup lang="ts">
// Výběr uhrazené zálohy pro samostatný přijatý daňový doklad k platbě (DDKP). Zálohy
// téhož dodavatele a měny nabízí server s návrhem podle pravidla párování (číslo zálohy
// v textu DDKP, stejné číslo dokladu dodavatele, částka a datum úhrady zálohy);
// zálohu, do které se DDKP nevejde, vybrat nejde.
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useToast } from '@/composables/useToast'
import { apiErrorMessage } from '@/api/errors'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { purchaseInvoicesApi, type TaxDocumentAdvanceCandidate } from '@/api/purchaseInvoices'

const props = defineProps<{
  open: boolean
  taxDocumentId: number
  currency: string
  busy?: boolean
}>()
const emit = defineEmits<{ pick: [id: number]; close: [] }>()

const { t } = useI18n()
const toast = useToast()
const candidates = ref<TaxDocumentAdvanceCandidate[]>([])
const loading = ref(false)

watch(() => props.open, async (open) => {
  if (!open) return
  loading.value = true
  candidates.value = []
  try {
    candidates.value = await purchaseInvoicesApi.taxDocumentAdvanceCandidates(props.taxDocumentId)
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    loading.value = false
  }
}, { immediate: true })
</script>

<template>
  <div v-if="open" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="emit('close')" data-test="tax-document-advance-modal">
    <div class="bg-surface rounded-lg shadow-xl max-w-lg w-full max-h-[80vh] overflow-hidden flex flex-col">
      <div class="px-5 py-3 border-b border-neutral-100 flex items-center justify-between">
        <h3 class="font-medium">{{ t('purchase_invoice.tax_document_link.modal_title') }}</h3>
        <button type="button" @click="emit('close')" class="cursor-pointer text-neutral-400 hover:text-neutral-600" :aria-label="t('common.close')">✕</button>
      </div>
      <div class="p-4 overflow-y-auto space-y-3">
        <p class="text-xs text-neutral-500">{{ t('purchase_invoice.tax_document_link.modal_hint') }}</p>
        <div v-if="loading" class="text-sm text-neutral-500">{{ t('common.loading') }}</div>
        <div v-else-if="candidates.length === 0" class="text-sm text-neutral-500">{{ t('purchase_invoice.tax_document_link.no_candidates') }}</div>
        <ul v-else class="space-y-2">
          <li v-for="cand in candidates" :key="cand.id">
            <button type="button" @click="emit('pick', cand.id)" :disabled="busy || !cand.fits" data-test="tax-document-advance-candidate"
              class="cursor-pointer w-full text-left px-3 py-2 border rounded-md hover:border-primary-400 hover:bg-primary-50 disabled:cursor-not-allowed disabled:opacity-50 flex flex-wrap justify-between items-start gap-x-3 gap-y-1"
              :class="cand.suggested ? 'border-primary-300 bg-primary-50/60' : 'border-neutral-200'">
              <span class="min-w-0">
                <span class="font-mono text-sm">{{ cand.varsymbol || cand.vendor_invoice_number || ('#' + cand.id) }}</span>
                <span v-if="cand.vendor_invoice_number && cand.varsymbol" class="ml-1 text-xs text-neutral-500 font-mono">{{ cand.vendor_invoice_number }}</span>
                <span v-if="cand.suggested && cand.key" class="block text-xs text-primary-700" data-test="tax-document-advance-suggested">
                  {{ t('purchase_invoice.tax_document_link.suggested', { key: t(`purchase_invoice.tax_document_link.key.${cand.key}`) }) }}
                </span>
                <span v-else-if="!cand.fits" class="block text-xs text-warning-700">{{ t('purchase_invoice.tax_document_link.exceeds') }}</span>
              </span>
              <span class="text-sm text-neutral-500 text-right">
                {{ formatDate(cand.issue_date) }} · {{ formatMoney(cand.total_with_vat, currency) }}
                <span class="block text-xs text-primary-700">
                  {{ t('purchase_invoice.advance_link.remaining', { amount: formatMoney(cand.remaining, currency) }) }}
                </span>
              </span>
            </button>
          </li>
        </ul>
      </div>
    </div>
  </div>
</template>
