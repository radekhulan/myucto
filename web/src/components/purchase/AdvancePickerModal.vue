<script setup lang="ts">
// Výběr dokladu k propojení záloha ↔ konečná faktura. Sdílí ho detail přijaté faktury
// (oba směry párování) i editor konečné faktury; kandidáty načte volající funkcí `load`,
// výběr vrací událostí `pick`.
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useToast } from '@/composables/useToast'
import { apiErrorMessage } from '@/api/errors'
import { formatDate, formatMoney } from '@/composables/useFormat'
import type { PurchaseInvoiceBrief } from '@/api/purchaseInvoices'

const props = defineProps<{
  open: boolean
  title: string
  emptyText: string
  load: () => Promise<PurchaseInvoiceBrief[]>
  busy?: boolean
}>()
const emit = defineEmits<{ pick: [id: number, candidate: PurchaseInvoiceBrief]; close: [] }>()

const { t } = useI18n()
const toast = useToast()
const candidates = ref<PurchaseInvoiceBrief[]>([])
const loading = ref(false)

// Druh dokladu ve výběru: zálohová faktura, nebo samostatný daňový doklad k platbě (nákup
// kartou). Opačný směr párování (vyúčtovací faktura k záloze) druh neukazuje.
function kindLabel(cand: PurchaseInvoiceBrief): string | null {
  if (cand.document_kind === 'advance') return t('purchase_invoice.advance_link.kind_advance')
  if (cand.document_kind === 'tax_document') return t('purchase_invoice.advance_link.kind_tax_document')
  return null
}

watch(() => props.open, async (open) => {
  if (!open) return
  loading.value = true
  candidates.value = []
  try {
    candidates.value = await props.load()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    loading.value = false
  }
}, { immediate: true })
</script>

<template>
  <div v-if="open" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="emit('close')">
    <div class="bg-surface rounded-lg shadow-xl max-w-lg w-full max-h-[80vh] overflow-hidden flex flex-col">
      <div class="px-5 py-3 border-b border-neutral-100 flex items-center justify-between">
        <h3 class="font-medium">{{ title }}</h3>
        <button type="button" @click="emit('close')" class="cursor-pointer text-neutral-400 hover:text-neutral-600" :aria-label="t('common.close')">✕</button>
      </div>
      <div class="p-4 overflow-y-auto">
        <div v-if="loading" class="text-sm text-neutral-500">{{ t('common.loading') }}</div>
        <div v-else-if="candidates.length === 0" class="text-sm text-neutral-500">{{ emptyText }}</div>
        <ul v-else class="space-y-2">
          <li v-for="cand in candidates" :key="cand.id">
            <button type="button" @click="emit('pick', cand.id, cand)" :disabled="busy"
              class="cursor-pointer w-full text-left px-3 py-2 border border-neutral-200 rounded-md hover:border-primary-400 hover:bg-primary-50 disabled:opacity-50 flex justify-between items-start gap-3">
              <span class="min-w-0">
                <span class="font-mono text-sm">{{ cand.varsymbol || cand.vendor_invoice_number || ('#' + cand.id) }}</span>
                <span v-if="kindLabel(cand)" class="ml-2 inline-flex items-center rounded px-1.5 py-0.5 text-[11px] font-medium whitespace-nowrap"
                  :class="cand.document_kind === 'tax_document' ? 'bg-warning-50 text-warning-700' : 'bg-primary-50 text-primary-700'"
                  data-test="advance-candidate-kind">{{ kindLabel(cand) }}</span>
                <span v-if="cand.tax_document_numbers" class="block text-xs text-neutral-500" data-test="advance-candidate-ddkp">
                  {{ t('purchase_invoice.advance_link.candidate_ddkp', { numbers: cand.tax_document_numbers }) }}
                </span>
                <span v-else-if="cand.deduction_mode === 'opening'" class="block text-xs text-warning-700" data-test="advance-candidate-opening">
                  {{ t(cand.opening_reason === 'before_accounting_start'
                    ? 'purchase_invoice.advance_link.candidate_before_start'
                    : 'purchase_invoice.advance_link.candidate_opening') }}
                </span>
                <span v-else-if="cand.deduction_mode === 'header' && cand.document_kind === 'advance'" class="block text-xs text-neutral-500">
                  {{ t('purchase_invoice.advance_link.candidate_header') }}
                </span>
                <span v-if="cand.source_draw_unverified" class="block text-xs text-warning-700" data-test="advance-candidate-unverified">
                  {{ t('purchase_invoice.advance_link.candidate_unverified') }}
                </span>
              </span>
              <span class="text-sm text-neutral-500 text-right whitespace-nowrap">
                {{ cand.issue_date ? formatDate(cand.issue_date) : '' }} · {{ formatMoney(cand.total_with_vat, cand.currency) }}
                <span v-if="cand.remaining != null" class="block text-xs text-primary-700" data-test="advance-candidate-remaining">
                  {{ t('purchase_invoice.advance_link.remaining', { amount: formatMoney(cand.remaining, cand.currency) }) }}
                </span>
              </span>
            </button>
          </li>
        </ul>
      </div>
    </div>
  </div>
</template>
