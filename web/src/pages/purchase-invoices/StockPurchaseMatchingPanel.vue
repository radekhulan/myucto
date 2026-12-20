<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { api } from '@/api/client'
import { apiErrorMessage } from '@/api/errors'
import { btnFilledSm, btnOutlineSm } from '@/components/ui/buttonStyles'
import { formatMoney, formatNumber } from '@/composables/useFormat'

interface InvoiceLine {
  id: number
  stock_item_id: number
  description: string
  remaining_qty: string
  remaining_value: string
}

interface ReceiptLine {
  id: number
  stock_item_id: number
  name: string
  doc_number: string
  remaining_qty: string
  remaining_value: string
}

interface PurchaseMatch {
  id: number
  quantity: string
  invoice_amount: string
  receipt_amount: string
  stock_document_id: number
  doc_number: string
  description: string
}

interface MatchingDetail {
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
const correctPrice = ref(false)
const price = ref<{ difference: string; receipt_amount: string; invoice_amount: string } | null>(null)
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
watch([selectedItem, selectedReceipt, quantity], () => {
  correctPrice.value = false
  price.value = null
  error.value = ''
})
watch([selectedItem, selectedReceipt, quantity, correctPrice], () => { requestId.value = '' })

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
      expected_difference: price.value?.difference,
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
      price.value = details
      correctPrice.value = false
    } else error.value = apiErrorMessage(e)
  } finally {
    if (path.value === destination) busy.value = false
  }
}

async function unlink(match: PurchaseMatch) {
  if (busy.value || !confirm(t('stock.purchase_match.confirm_unlink', { number: match.doc_number }))) return
  const destination = path.value
  busy.value = true
  error.value = ''
  try {
    await api.delete(`${destination}/${match.id}`)
    if (path.value !== destination) return
    emit('changed')
    await load(receiptNumber.value.trim())
  } catch (e) {
    if (path.value === destination) error.value = apiErrorMessage(e)
  } finally {
    if (path.value === destination) busy.value = false
  }
}
</script>

<template>
  <section v-if="data?.enabled || error" class="mt-4 overflow-hidden rounded-lg border border-neutral-200 bg-surface shadow-sm">
    <h3 class="border-b border-neutral-200 px-5 py-3 text-sm font-semibold text-neutral-700">
      {{ t('stock.purchase_match.title') }}
    </h3>
    <p v-if="error" role="alert" class="px-5 py-3 text-sm text-danger-600">{{ error }}</p>
    <ul v-if="data?.matches.length" class="divide-y divide-neutral-100">
      <li v-for="match in data.matches" :key="match.id" class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm">
        <RouterLink :to="`/stock/documents/${match.stock_document_id}`" class="font-medium text-primary-600">
          {{ match.doc_number }}
        </RouterLink>
        <span>{{ match.description }}</span>
        <span class="tabular-nums">{{ formatNumber(Number(match.quantity)) }} · {{ formatMoney(Number(match.invoice_amount), 'CZK') }}</span>
        <button v-if="canWrite" type="button" :class="btnOutlineSm('danger')" :disabled="busy" @click="unlink(match)">
          {{ t('stock.purchase_match.unlink') }}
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
            {{ t('stock.purchase_match.search') }}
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
              {{ line.name }} · {{ formatNumber(Number(line.remaining_qty)) }} · {{ formatMoney(Number(line.remaining_value), 'CZK') }}
            </option>
          </select>
        </label>
        <div v-if="selectedReceipt" class="flex flex-wrap items-end gap-3">
          <label>
            <span class="mb-1 block font-medium">{{ t('stock.purchase_match.quantity') }}</span>
            <input v-model="quantity" inputmode="decimal" pattern="[0-9]+([.,][0-9]{1,3})?" required
              class="w-32 rounded-md border border-neutral-300 bg-surface px-2 py-1.5" />
          </label>
          <p v-if="price" role="alert" class="w-full text-warning-700">
            {{ t('stock.purchase_match.difference', { invoice: formatMoney(Number(price.invoice_amount), 'CZK'),
              receipt: formatMoney(Number(price.receipt_amount), 'CZK'), difference: formatMoney(Number(price.difference), 'CZK') }) }}
          </p>
          <label v-if="price" class="flex items-center gap-2 py-2">
            <input v-model="correctPrice" type="checkbox" />
            {{ t('stock.purchase_match.correct_price') }}
          </label>
          <button type="submit" :class="btnFilledSm('primary')" :disabled="busy || !quantity || (!!price && !correctPrice)">
            {{ t('stock.purchase_match.match') }}
          </button>
        </div>
      </fieldset>
    </form>
  </section>
</template>
