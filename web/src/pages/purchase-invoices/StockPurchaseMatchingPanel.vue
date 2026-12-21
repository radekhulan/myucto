<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import StockDatedCostBreakdown from '@/components/stock/StockDatedCostBreakdown.vue'
import type { StockDatedCostPart } from '@/api/stock'
import { RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { api } from '@/api/client'
import { apiErrorMessage } from '@/api/errors'
import { btnFilledSm, btnOutlineSm } from '@/components/ui/buttonStyles'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import DateInput from '@/components/ui/DateInput.vue'
import TabIcon from '@/components/ui/TabIcon.vue'
import { formatDate, formatMoney, formatNumber } from '@/composables/useFormat'

interface InvoiceLine {
  id: number
  stock_item_id: number
  description: string
  remaining_qty: string
  remaining_value: string
}

interface ReceiptLine {
  partner_name?: string | null
  id: number
  stock_item_id: number
  name: string
  doc_number: string
  remaining_qty: string
  remaining_value: string
}

interface PurchaseMatch {
  partner_evidence?: string | null
  id: number
  quantity: string
  invoice_amount: string
  receipt_amount: string
  stock_document_id: number
  correction_date?: string | null
  correction_entry_id?: number | null
  doc_number: string
  description: string
}

interface MatchingDetail {
  dated_costs_enabled?: boolean
  enabled: boolean
  items: InvoiceLine[]
  receipts: ReceiptLine[]
  matches: PurchaseMatch[]
}

const props = defineProps<{ invoiceId: number; canWrite: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const data = ref<MatchingDetail | null>(null)
const busy = ref(false)
const error = ref('')
const receiptNumber = ref('')
const searched = ref(false)
const selectedItem = ref<number | null>(null)
const selectedReceipt = ref<number | null>(null)
const quantity = ref('')
const evidence = ref('')
watch(selectedReceipt, () => { evidence.value = '' })
const correctPrice = ref(false)
const correctionDate = ref('')
const reversalDate = ref('')
const pendingUnlink = ref<PurchaseMatch>()
const price = ref<{
  breakdown?: StockDatedCostPart[]
  difference: string; receipt_amount: string; invoice_amount: string
  correction_date?: string | null; expected_impact?: string; stock_value?: string; expense_value?: string
} | null>(null)
const requestId = ref('')
let loadVersion = 0

const path = computed(() => `/purchase-invoices/${props.invoiceId}/stock-matches`)
const invoiceItem = computed(() => data.value?.items.find(item => Number(item.id) === selectedItem.value))
const receiptChoices = computed(() =>
  (data.value?.receipts ?? []).filter(receipt => Number(receipt.stock_item_id) === Number(invoiceItem.value?.stock_item_id)),
)

async function load(number = '') {
  const version = ++loadVersion
  const destination = path.value
  busy.value = true
  error.value = ''
  try {
    const response = await api.get<MatchingDetail>(destination, { params: { receipt_number: number } })
    if (version === loadVersion) data.value = response.data
  } catch (e) {
    if (version === loadVersion) error.value = apiErrorMessage(e)
  } finally {
    if (version === loadVersion) busy.value = false
  }
}

function search() {
  searched.value = true
  selectedReceipt.value = null
  return load(receiptNumber.value.trim())
}

watch(() => props.invoiceId, () => {
  data.value = null
  correctionDate.value = ''
  reversalDate.value = ''
  pendingUnlink.value = undefined
  price.value = null
  receiptNumber.value = ''
  searched.value = false
  selectedItem.value = null
  selectedReceipt.value = null
  quantity.value = ''
  correctPrice.value = false
  requestId.value = ''
  void load()
}, { immediate: true })

watch([selectedItem, receiptNumber], () => { selectedReceipt.value = null })
watch(receiptNumber, () => {
  searched.value = false
  if (data.value) data.value.receipts = []
})
watch([selectedItem, selectedReceipt, quantity, correctionDate, evidence], () => {
  correctPrice.value = false
  price.value = null
  error.value = ''
})
watch([selectedItem, selectedReceipt, quantity, correctPrice, correctionDate, evidence], () => { requestId.value = '' })

async function save() {
  if (busy.value || !selectedItem.value || !selectedReceipt.value || !quantity.value || (price.value && !correctPrice.value)) return
  const destination = path.value
  busy.value = true
  error.value = ''
  try {
    requestId.value ||= crypto.randomUUID()
    await api.post(destination, {
      purchase_invoice_item_id: selectedItem.value,
      stock_document_line_id: selectedReceipt.value,
      quantity: quantity.value.replace(',', '.'),
      correct_price: correctPrice.value,
      partner_evidence: evidence.value.trim() || undefined,
      expected_difference: price.value?.difference,
      expected_impact: price.value?.expected_impact,
      correction_date: price.value?.correction_date || correctionDate.value || undefined,
      request_id: requestId.value,
    })
    if (path.value !== destination) return
    selectedItem.value = null
    selectedReceipt.value = null
    quantity.value = ''
    correctPrice.value = false
    emit('changed')
    await load(receiptNumber.value.trim())
  } catch (e) {
    if (path.value !== destination) return
    const details = (e as any)?.response?.data?.error
    if (details?.code === 'stock.error.stock_match_price_difference' && typeof details.difference === 'string') {
      if (details.correction_date && !details.expected_impact) {
        price.value = null
        error.value = t(data.value?.dated_costs_enabled ? 'stock.purchase_match.open_date' : 'stock.purchase_match.enable_settlements')
      } else {
        price.value = details
      }
      correctPrice.value = false
    } else {
      if ((e as any)?.response?.status === 409) {
        price.value = null
        correctPrice.value = false
      }
      error.value = apiErrorMessage(e)
    }
  } finally {
    if (path.value === destination) busy.value = false
  }
}

function unlinkQuestion(match: PurchaseMatch) {
  return match.correction_date || reversalDate.value
    ? t('stock.purchase_match.dated_unlink', { number: match.doc_number, date: reversalDate.value ? formatDate(reversalDate.value) : t('stock.purchase_match.today') })
    : t('stock.purchase_match.confirm_unlink', { number: match.doc_number })
}

async function unlink() {
  const match = pendingUnlink.value
  if (busy.value || !props.canWrite || !match) return
  const destination = path.value
  busy.value = true
  error.value = ''
  try {
    await api.delete(`${destination}/${match.id}`, reversalDate.value ? { data: { correction_date: reversalDate.value } } : {})
    if (path.value !== destination) return
    emit('changed')
    await load(receiptNumber.value.trim())
  } catch (e) {
    if (path.value === destination) error.value = apiErrorMessage(e)
  } finally {
    if (path.value === destination) {
      busy.value = false
      pendingUnlink.value = undefined
    }
  }
}
</script>

<template>
  <section v-if="data?.enabled || error" class="mt-4 overflow-hidden rounded-lg border border-neutral-200 bg-surface shadow-sm">
    <h3 class="border-b border-neutral-200 px-5 py-3 text-sm font-semibold text-neutral-700">
      {{ t('stock.purchase_match.title') }}
    </h3>
    <p v-if="error" role="alert" class="px-5 py-3 text-sm text-danger-600">{{ error }}</p>
    <label v-if="canWrite && data?.matches.length && (data.dated_costs_enabled || data.matches.some(m => m.correction_date))" class="block max-w-sm px-5 pt-3 text-sm">
      {{ t('stock.purchase_match.reversal_date') }}
      <DateInput v-model="reversalDate" :disabled="busy" class="form-input" />
    </label>
    <ul v-if="data?.matches.length" class="divide-y divide-neutral-100">
      <li v-for="match in data.matches" :key="match.id" class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm">
        <RouterLink :to="`/stock/documents/${match.stock_document_id}`" class="font-medium text-primary-600">
          {{ match.doc_number }}
        </RouterLink>
        <span>{{ match.description }}</span>
        <RouterLink v-if="match.correction_entry_id" :to="{ name: 'accounting-journal', query: { entry_id: match.correction_entry_id } }" class="text-primary-700 underline">
          {{ t('stock.acquisition.entry') }} #{{ match.correction_entry_id }}
        </RouterLink>
        <span v-if="match.partner_evidence">{{ match.partner_evidence }}</span>
        <span v-if="match.correction_date">{{ t('stock.purchase_match.dated_note', { date: formatDate(match.correction_date) }) }}</span>
        <span class="tabular-nums">{{ formatNumber(Number(match.quantity)) }} · {{ formatMoney(Number(match.invoice_amount), 'CZK') }}</span>
        <button v-if="canWrite" type="button" :class="btnOutlineSm('danger')" :disabled="busy" @click="pendingUnlink = match">
          <TabIcon name="x" /> {{ t('stock.purchase_match.unlink') }}
        </button>
      </li>
    </ul>
    <form v-if="canWrite && data?.items.length" class="px-5 py-4 text-sm" @submit.prevent="save">
      <fieldset :disabled="busy" class="min-w-0 space-y-3">
        <label class="block">
          <span class="mb-1 block font-medium">{{ t('stock.purchase_match.invoice_item') }}</span>
          <select v-model="selectedItem" class="w-full rounded-md border border-neutral-300 bg-surface px-2 py-1.5" required>
            <option :value="null" disabled>{{ t('stock.purchase_match.choose') }}</option>
            <option v-for="line in data.items" :key="line.id" :value="Number(line.id)">
              {{ line.description }} · {{ formatNumber(Number(line.remaining_qty)) }} · {{ formatMoney(Number(line.remaining_value), 'CZK') }}
            </option>
          </select>
        </label>
        <div class="flex items-end gap-2">
          <label class="min-w-0 flex-1">
            <span class="mb-1 block font-medium">{{ t('stock.purchase_match.receipt_number') }}</span>
            <input v-model="receiptNumber" maxlength="30" class="w-full rounded-md border border-neutral-300 bg-surface px-2 py-1.5"
              @keydown.enter.prevent="search" />
          </label>
          <button type="button" :class="btnOutlineSm('neutral')" :disabled="busy || !receiptNumber.trim()" @click="search">
            <TabIcon name="search" /> {{ t('stock.purchase_match.search') }}
          </button>
        </div>
        <p v-if="searched && selectedItem && !busy && receiptChoices.length === 0" class="text-neutral-500">
          {{ t('stock.purchase_match.no_receipt_lines') }}
        </p>
        <label v-if="receiptChoices.length" class="block">
          <span class="mb-1 block font-medium">{{ t('stock.purchase_match.receipt_item') }}</span>
          <select v-model="selectedReceipt" class="w-full rounded-md border border-neutral-300 bg-surface px-2 py-1.5" required>
            <option :value="null" disabled>{{ t('stock.purchase_match.choose') }}</option>
            <option v-for="line in receiptChoices" :key="line.id" :value="Number(line.id)">
              {{ line.name }} {{ line.partner_name }} · {{ formatNumber(Number(line.remaining_qty)) }} · {{ formatMoney(Number(line.remaining_value), 'CZK') }}
            </option>
          </select>
        </label>
        <div v-if="selectedReceipt" class="flex flex-wrap items-end gap-3">
          <label>
            <span class="mb-1 block font-medium">{{ t('stock.purchase_match.quantity') }}</span>
            <input v-model="quantity" inputmode="decimal" pattern="[0-9]+([.,][0-9]{1,3})?" required
              class="w-32 rounded-md border border-neutral-300 bg-surface px-2 py-1.5" />
          </label>
          <label v-if="data.dated_costs_enabled" class="max-w-sm">
            <span class="mb-1 block font-medium">{{ t('stock.purchase_match.correction_date') }}</span>
            <DateInput v-model="correctionDate" :disabled="busy" class="form-input" />
            <span class="mt-1 block text-xs text-neutral-500">{{ t('stock.purchase_match.date_help') }}</span>
          </label>
          <label class="grid w-full gap-1">{{ t('stock.price_credit.partner') }}
            <input v-model="evidence" class="form-input" maxlength="500" />
          </label>
          <div v-if="price?.correction_date" role="alert" class="w-full rounded-md bg-warning-50 p-3 text-warning-800">
            <StockDatedCostBreakdown v-if="price.breakdown?.length" :parts="price.breakdown" />
            <p>{{ t('stock.purchase_match.dated_note', { date: formatDate(price.correction_date) }) }}</p>
            <p>{{ t('stock.purchase_match.split', { difference: formatMoney(Number(price.difference), 'CZK'),
              stock: formatMoney(Number(price.stock_value), 'CZK'), expense: formatMoney(Number(price.expense_value), 'CZK') }) }}</p>
          </div>
          <p v-else-if="price" role="alert" class="w-full text-warning-700">
            {{ t('stock.purchase_match.difference', { invoice: formatMoney(Number(price.invoice_amount), 'CZK'),
              receipt: formatMoney(Number(price.receipt_amount), 'CZK'), difference: formatMoney(Number(price.difference), 'CZK') }) }}
          </p>
          <label v-if="price" class="flex items-center gap-2 py-2">
            <input v-model="correctPrice" type="checkbox" />
            {{ t(price.correction_date ? 'stock.purchase_match.confirm_dated' : 'stock.purchase_match.correct_price') }}
          </label>
          <button type="submit" :class="btnFilledSm('primary')" :disabled="busy || !quantity || (!!price && !correctPrice)">
            <TabIcon name="check" /> {{ t('stock.purchase_match.match') }}
          </button>
        </div>
      </fieldset>
    </form>
    <ConfirmDialog v-if="pendingUnlink" :title="t('stock.purchase_match.unlink')" :message="unlinkQuestion(pendingUnlink)"
      :confirm-label="t('stock.purchase_match.unlink')" :busy="busy" @confirm="unlink" @cancel="pendingUnlink = undefined" />
  </section>
</template>
