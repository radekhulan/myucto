<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { BankTransaction } from '@/api/bank'
import { invoicesApi } from '@/api/invoices'
import { otherItemsApi } from '@/api/otherItems'
import { purchaseInvoicesApi } from '@/api/purchaseInvoices'
import PdfFrame from '@/components/documents/PdfFrame.vue'
import { btnOutlineSm, btnOutlineSmWrap, ICONS } from '@/components/ui/buttonStyles'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { useAuthStore } from '@/stores/auth'

const props = defineProps<{ transaction: BankTransaction }>()
const { t } = useI18n()
const auth = useAuthStore()

const types = {
  issued: { path: '/invoices', permission: 'invoices' },
  received: { path: '/purchase-invoices', permission: 'purchase_invoices' },
  other: { path: '/other-items', permission: 'other_items' },
} as const

type DocumentType = keyof typeof types
interface Match {
  type: DocumentType
  id: number
  number?: string | null
  party?: string | null
}
interface Preview {
  detailsTitle?: string | null
  dueDate?: string | null
  total: number
  currency: string
  file?: { url: string; kind: 'pdf' | 'image'; alternative?: string }
}

const documents = computed(() => {
  const tx = props.transaction
  const matches: Match[] = [
    ...(tx.matched_invoices ?? []).map(item => ({
      type: 'issued' as const, id: item.invoice_id, number: item.varsymbol, party: item.client_name,
    })),
    ...(tx.matched_purchase_invoices ?? []).map(item => ({
      type: 'received' as const, id: item.purchase_invoice_id, number: item.ref, party: item.vendor_name,
    })),
    ...(tx.matched_other_items ?? []).map(item => ({
      type: 'other' as const, id: item.other_item_id, number: item.document_no, party: item.partner_name,
    })),
  ]
  if (tx.matched_invoice_id) matches.push({
    type: 'issued', id: tx.matched_invoice_id, number: tx.matched_varsymbol, party: tx.matched_client_name,
  })
  if (tx.matched_purchase_invoice_id) matches.push({
    type: 'received', id: tx.matched_purchase_invoice_id, number: tx.matched_purchase_ref, party: tx.matched_vendor_name,
  })
  const keys = new Set<string>()
  return matches.flatMap(match => {
    const kind = types[match.type]
    const key = `${match.type}:${match.id}`
    if (keys.has(key) || !auth.canRead(kind.permission)) return []
    keys.add(key)
    return [{ ...match, key, label: match.number || `#${match.id}`, to: `${kind.path}/${match.id}` }]
  })
})

const selected = ref<string>()
const document = computed(() => documents.value.find(item => item.key === selected.value) ?? documents.value[0])
const open = ref(true)
const preview = ref<Preview | null>(null)
const result = ref<'idle' | 'loading' | 'ready' | 'error'>('idle')

async function loadPreview(match: Match): Promise<Preview> {
  if (match.type === 'issued') {
    const invoice = await invoicesApi.get(match.id)
    return {
      detailsTitle: invoice.client_company_name,
      dueDate: invoice.due_date,
      total: invoice.total_with_vat,
      currency: invoice.currency,
      file: { kind: 'pdf', url: invoice.imported_pdf_path
        ? invoicesApi.importedPdfUrl(match.id, true) : invoicesApi.pdfUrl(match.id) },
    }
  }
  if (match.type === 'received') {
    const invoice = await purchaseInvoicesApi.get(match.id)
    const generated = purchaseInvoicesApi.ourPdfUrl(match.id, true)
    const name = invoice.pdf_original_name || invoice.pdf_path || ''
    const image = /\.(jpe?g|png|webp|gif|bmp|heic|heif)$/i.test(name)
    const original = invoice.pdf_path && (image || /\.pdf$/i.test(name))
    return {
      detailsTitle: invoice.vendor_company_name,
      dueDate: invoice.due_date,
      total: invoice.total_with_vat,
      currency: invoice.currency,
      file: { kind: original && image ? 'image' : 'pdf',
        url: original ? purchaseInvoicesApi.pdfUrl(match.id, true) : generated,
        alternative: original && image ? generated : undefined },
    }
  }
  const item = await otherItemsApi.get(match.id)
  return { detailsTitle: item.title, dueDate: item.due_on, total: item.amount, currency: item.currency }
}

watch([() => document.value?.key, open], async ([key, visible], _, onCleanup) => {
  preview.value = null
  result.value = 'idle'
  if (!visible || !key || !document.value) return
  let cancelled = false
  onCleanup(() => { cancelled = true })
  result.value = 'loading'
  try {
    const data = await loadPreview(document.value)
    if (!cancelled) {
      preview.value = data
      result.value = 'ready'
    }
  } catch {
    if (!cancelled) result.value = 'error'
  }
}, { immediate: true })

function replaceImageWithPdf() {
  const alternative = preview.value?.file?.alternative
  if (preview.value && alternative) preview.value.file = { kind: 'pdf', url: alternative }
}
</script>

<template>
  <section v-if="document" data-test="bank-matched-document-preview" class="mt-3 min-w-0 overflow-hidden rounded-lg border border-neutral-200 bg-surface">
    <header class="flex flex-wrap items-center justify-between gap-2 px-3 py-2.5 sm:px-4">
      <h3 class="min-w-0 break-words text-sm font-semibold">
        {{ t('bank.matched_preview.title') }}
      </h3>
      <div class="flex flex-wrap items-center gap-2">
        <RouterLink :to="document.to" :class="btnOutlineSm()" class="whitespace-nowrap" data-test="bank-matched-open-document">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.doc" /></svg>
          {{ t('bank.matched_preview.open_document') }}
        </RouterLink>
        <button type="button" :class="btnOutlineSm()" class="whitespace-nowrap" :aria-expanded="open" @click="open = !open">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="open ? ICONS.eyeOff : ICONS.eye" /></svg>
          {{ t(open ? 'bank.matched_preview.hide' : 'bank.matched_preview.show') }}
        </button>
      </div>
    </header>
    <div v-if="open" class="border-t border-neutral-200">
      <div class="space-y-2 px-3 py-2.5 sm:px-4">
        <div v-if="documents.length > 1" class="flex flex-wrap gap-1.5" role="group" :aria-label="t('bank.matched_preview.documents')">
          <button v-for="item in documents" :key="item.key" type="button" :class="btnOutlineSmWrap(item.key === document.key ? 'primary' : 'neutral')"
            :aria-pressed="document.key === item.key" @click="selected = item.key">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.doc" /></svg>
            <span class="min-w-0 [overflow-wrap:anywhere]">{{ item.label }}</span>
          </button>
        </div>
        <div class="flex min-w-0 flex-wrap items-baseline gap-x-3 gap-y-1 text-sm">
          <span class="min-w-0 break-words font-mono font-semibold">{{ document.label }}</span>
          <span v-if="preview?.detailsTitle || document.party" class="min-w-0 break-words">{{ preview?.detailsTitle || document.party }}</span>
          <dl v-if="preview" class="flex min-w-0 flex-wrap gap-x-3 gap-y-1 text-xs text-neutral-500">
            <div class="flex flex-wrap gap-1">
              <dt>{{ t('bank.matched_preview.total') }}</dt>
              <dd class="font-mono font-semibold text-neutral-800">{{ formatMoney(preview.total, preview.currency) }}</dd>
            </div>
            <div v-if="preview.dueDate" class="flex flex-wrap gap-1">
              <dt>{{ t('common.document_dates.due') }}</dt>
              <dd class="text-neutral-800">{{ formatDate(preview.dueDate) }}</dd>
            </div>
          </dl>
        </div>
        <p v-if="result === 'loading'" role="status" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
        <p v-else-if="result === 'error'" role="status" class="text-sm text-neutral-500">{{ t('bank.matched_preview.unavailable') }}</p>
      </div>
      <PdfFrame v-if="preview?.file?.kind === 'pdf'" :src="preview.file.url" :title="document.label"
        class="block h-[clamp(20rem,60dvh,44rem)] w-full border-0 border-t border-neutral-200 bg-neutral-50" />
      <div v-else-if="preview?.file?.kind === 'image'" class="overflow-auto border-t border-neutral-200 bg-neutral-50 p-2">
        <img :src="preview.file.url" :alt="document.label" class="mx-auto block max-h-[60dvh] max-w-full object-contain" @error="replaceImageWithPdf" />
      </div>
    </div>
  </section>
</template>
