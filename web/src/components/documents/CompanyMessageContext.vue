<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { companyMessageContextApi, type CompanyMessageContext, type CompanyMessageContextRef } from '@/api/companyMessageContext'
import { invoicesApi } from '@/api/invoices'
import { purchaseInvoicesApi } from '@/api/purchaseInvoices'
import PdfCanvasViewer from '@/components/documents/PdfCanvasViewer.vue'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

const props = defineProps<{ topicId?: number; context?: CompanyMessageContextRef | null }>()
const emit = defineEmits<{ loaded: [context: CompanyMessageContext] }>()
const { t } = useI18n()
const auth = useAuthStore()
const supplier = useSupplierStore()
const related = ref<CompanyMessageContext | null>(null)
const previewOpen = ref(false)
const originalUnavailable = ref(false)

watch(
  [() => props.topicId, () => props.context?.kind, () => props.context?.target_id, () => supplier.currentSupplierId],
  async ([topicId, kind, id], _previous, onCleanup) => {
    let active = true
    onCleanup(() => { active = false })
    related.value = null
    previewOpen.value = false
    originalUnavailable.value = false
    try {
      const context = topicId ? await companyMessageContextApi.get(topicId)
        : (kind && id ? (await companyMessageContextApi.find(kind, id)).context : null)
      if (active && context) {
        related.value = context
        emit('loaded', context)
      }
    } catch {
      // Odkaz je doplněk tématu a dostupnost zdrojového dokladu se může mezitím změnit.
    }
  },
  { immediate: true },
)

const invoice = computed(() => related.value?.invoice)
const invoiceLabel = computed(() => t(related.value?.kind === 'sales_invoice'
  ? 'company_message_context.sales_invoice' : 'company_message_context.purchase_invoice'))
const invoiceNumber = computed(() => invoice.value?.number || invoice.value?.vendor_number)
const previewUrl = computed(() => {
  const context = related.value
  if (!context?.invoice) return null
  const id = context.target_id
  const original = context.invoice.has_original_pdf && !originalUnavailable.value
  if (context.kind === 'sales_invoice') {
    return original ? invoicesApi.importedPdfUrl(id, true) : invoicesApi.pdfUrl(id)
  }
  if (context.kind === 'purchase_invoice') {
    return original ? purchaseInvoicesApi.pdfUrl(id, true) : purchaseInvoicesApi.ourPdfUrl(id, true)
  }
  return null
})

const destination = computed(() => {
  if (!related.value) return null
  const { kind, target_id: id, statement_id: statementId } = related.value
  switch (kind) {
    case 'document':
      return { name: 'document-detail', params: { id } }
    case 'purchase_invoice':
      return { name: 'purchase-invoice-detail', params: { id } }
    case 'sales_invoice':
      return { name: 'invoice-detail', params: { id } }
    case 'incoming_document':
      return { name: 'purchase-invoice-submissions', query: { focus_doc: String(id) } }
    case 'document_request':
      return { name: auth.isClientRole ? 'portal-document-requests' : 'document-requests', hash: `#document-request-${id}` }
    case 'bank_transaction':
      return statementId ? { name: 'bank-detail', params: { id: statementId }, query: { tx: String(id), detail: '1' } } : null
  }
})
</script>

<template>
  <div v-if="related && destination">
    <article v-if="invoice" class="overflow-hidden rounded-lg border border-neutral-200 bg-neutral-50" data-test="company-message-invoice">
      <div class="flex flex-wrap items-start justify-between gap-3 p-3 sm:p-4">
        <div class="flex min-w-0 items-center gap-3">
          <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-md bg-primary-100 text-primary-700">
            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.doc" />
            </svg>
          </div>
          <div class="min-w-0">
            <p class="text-xs font-medium text-neutral-600">{{ invoiceLabel }}</p>
            <p class="break-words font-semibold text-neutral-900">{{ invoiceNumber || t('company_message_context.invoice_number_missing') }}</p>
          </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <RouterLink :to="destination" :class="btnOutline('neutral')">
            <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" />
            </svg>
            {{ t('company_message_context.invoice_link') }}
          </RouterLink>
          <button v-if="previewUrl" type="button" :class="btnOutline('primary')" :aria-expanded="previewOpen" @click="previewOpen = !previewOpen">
            <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round" :d="previewOpen ? ICONS.eyeOff : ICONS.eye" />
            </svg>
            {{ t(previewOpen ? 'company_message_context.hide_pdf_preview' : 'company_message_context.pdf_preview') }}
          </button>
        </div>
      </div>
      <dl class="grid grid-cols-2 gap-x-4 gap-y-3 border-t border-neutral-200 p-3 text-sm sm:grid-cols-3 sm:p-4">
        <div v-if="invoice.vendor_name" class="min-w-0">
          <dt class="text-xs text-neutral-600">{{ t('company_message_context.vendor') }}</dt>
          <dd class="break-words font-medium">{{ invoice.vendor_name }}</dd>
        </div>
        <div v-if="invoice.customer_name" class="min-w-0">
          <dt class="text-xs text-neutral-600">{{ t('company_message_context.customer') }}</dt>
          <dd class="break-words font-medium">{{ invoice.customer_name }}</dd>
        </div>
        <div>
          <dt class="text-xs text-neutral-600">{{ t('company_message_context.payment_vs') }}</dt>
          <dd class="font-mono font-medium">{{ invoice.payment_vs ?? '—' }}</dd>
        </div>
        <div v-if="invoice.vendor_number && invoice.vendor_number !== invoiceNumber" class="min-w-0">
          <dt class="text-xs text-neutral-600">{{ t('company_message_context.vendor_number') }}</dt>
          <dd class="break-words font-medium">{{ invoice.vendor_number }}</dd>
        </div>
        <div v-if="invoice.issue_date">
          <dt class="text-xs text-neutral-600">{{ t('company_message_context.issued_on') }}</dt>
          <dd><time :datetime="invoice.issue_date">{{ formatDate(invoice.issue_date) }}</time></dd>
        </div>
        <div>
          <dt class="text-xs text-neutral-600">{{ t('company_message_context.invoice_total') }}</dt>
          <dd class="font-medium tabular-nums">{{ formatMoney(invoice.total, invoice.currency) }}</dd>
        </div>
      </dl>
      <div v-if="previewOpen && previewUrl" class="border-t border-neutral-200 p-2 sm:p-3">
        <p v-if="originalUnavailable && invoice.has_original_pdf" class="mb-2 text-xs text-neutral-600">
          {{ t('company_message_context.generated_preview') }}
        </p>
        <PdfCanvasViewer :src="previewUrl" :title="[invoiceLabel, invoiceNumber].filter(Boolean).join(' ')" class="max-h-[65dvh] rounded-md"
          @error="originalUnavailable = true" />
      </div>
    </article>
    <RouterLink v-else :to="destination" class="inline-flex items-center gap-1.5 text-sm text-primary-700 hover:underline">
      <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" />
      </svg>
      {{ t(`company_message_context.target.${related.kind}`, { id: related.target_id }) }}
    </RouterLink>
  </div>
</template>
