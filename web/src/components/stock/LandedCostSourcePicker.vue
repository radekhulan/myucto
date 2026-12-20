<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { purchaseInvoicesApi, type PurchaseInvoice, type PurchaseInvoiceListItem } from '@/api/purchaseInvoices'
import { apiErrorMessage } from '@/api/errors'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { isTextItem } from '@/utils/invoiceTextRow'

const props = defineProps<{
  invoiceId?: number
  itemId?: number
  disabled?: boolean
  excludedInvoiceId?: number
  excludedItemIds?: number[]
}>()
const emit = defineEmits<{
  change: [value: { purchase_invoice_id?: number; purchase_invoice_item_id?: number; description?: string }]
}>()
const { t } = useI18n()
const options = ref<PurchaseInvoiceListItem[]>([])
const invoice = ref<PurchaseInvoice | null>(null)
const searching = ref(false)
const loading = ref(false)
const error = ref('')
let searchVersion = 0

const invoiceOptions = computed(() => options.value.map(row => ({
  value: row.id,
  label: row.vendor_invoice_number || row.varsymbol || row.vendor_company_name,
  secondary: [row.vendor_company_name, row.issue_date].filter(Boolean).join(' · '),
})))
const selectedInvoice = computed(() => invoice.value ? {
  value: invoice.value.id,
  label: invoice.value.vendor_invoice_number || invoice.value.varsymbol || invoice.value.vendor_company_name || '',
  secondary: invoice.value.vendor_company_name,
} : null)
const items = computed(() => (invoice.value?.items ?? []).flatMap(item =>
  item.id && !invoice.value?.is_fixed_asset && item.expense_kind !== 'fixed_asset'
    && !isTextItem(item) && !item.stock_item_id && !item.advance_purchase_invoice_id
    && Number(item.total_without_vat ?? item.quantity * item.unit_price_without_vat) > 0
    && !(invoice.value?.id === props.excludedInvoiceId && props.excludedItemIds?.includes(item.id))
    ? [{ value: item.id, label: item.description }]
    : [],
))

watch(() => props.invoiceId, async (id, _, onCleanup) => {
  let stale = false
  onCleanup(() => { stale = true })
  invoice.value = null
  error.value = ''
  loading.value = !!id
  if (!id) return
  try {
    const found = await purchaseInvoicesApi.get(id)
    if (!stale) invoice.value = found
  } catch (e) {
    if (!stale) error.value = apiErrorMessage(e)
  } finally {
    if (!stale) loading.value = false
  }
}, { immediate: true })

async function searchInvoices(query: string) {
  const version = ++searchVersion
  const q = query.trim()
  if (q.length < 2) {
    options.value = []
    searching.value = false
    return
  }
  searching.value = true
  error.value = ''
  try {
    const result = await purchaseInvoicesApi.listGrouped({
      q, booked: '1', document_kind: ['invoice', 'receipt'], per_page: 15,
    })
    if (version === searchVersion) options.value = result.data.flatMap(group => group.invoices)
  } catch (e) {
    if (version === searchVersion) {
      options.value = []
      error.value = apiErrorMessage(e)
    }
  } finally {
    if (version === searchVersion) searching.value = false
  }
}

function chooseInvoice(id: number | null) {
  if (id === (props.invoiceId ?? null)) return
  emit('change', { purchase_invoice_id: id ?? undefined, purchase_invoice_item_id: undefined })
}

function chooseItem(id: number | null) {
  emit('change', {
    purchase_invoice_id: props.invoiceId,
    purchase_invoice_item_id: id ?? undefined,
    description: items.value.find(item => item.value === id)?.label,
  })
}
</script>

<template>
  <div class="space-y-2" data-test="landed-cost-source">
    <div class="grid gap-2 sm:grid-cols-2">
      <SearchableSelect
        :model-value="invoiceId ?? null" :options="invoiceOptions" :selected-option="selectedInvoice"
        :placeholder="t('stock.landed_source.invoice_search')" :aria-label="t('stock.landed_source.invoice')"
        :no-results-label="t('stock.landed_source.invoice_empty')" :loading-label="t('common.loading')"
        remote teleport :disabled="disabled" :loading="searching"
        @search="searchInvoices" @update:model-value="chooseInvoice" />
      <SearchableSelect
        :model-value="itemId ?? null" :options="items" :placeholder="t('stock.landed_source.item')"
        :aria-label="t('stock.landed_source.item')" :no-results-label="t('stock.landed_source.item_empty')"
        teleport :disabled="disabled || !invoice || loading"
        @update:model-value="chooseItem" />
    </div>
    <p v-if="error" role="alert" class="text-xs text-danger-600">{{ error }}</p>
  </div>
</template>
