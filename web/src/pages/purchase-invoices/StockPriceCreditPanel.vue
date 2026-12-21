<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '@/api/client'
import { apiErrorMessage } from '@/api/errors'
import { purchaseInvoicesApi } from '@/api/purchaseInvoices'
import type { StockDatedCostPart } from '@/api/stock'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { useDemoMode } from '@/composables/useDemoMode'
import { appIsoDate } from '@/utils/date'
import { btnFilledSm, btnOutlineSm } from '@/components/ui/buttonStyles'
import TabIcon from '@/components/ui/TabIcon.vue'
import DateInput from '@/components/ui/DateInput.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import StockDatedCostBreakdown from '@/components/stock/StockDatedCostBreakdown.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'

interface Detail {
  parent_id: number | null
  purchases: number[]
  claim_date: string | null
  items: { id: number; description: string; stock_item_id: number; vat_rate_snapshot: string; amount: string }[]
  sources: { id: number; purchase_id: number; doc_number: string; line_no: number; stock_item_id: number; available: string; vat_rate_snapshot: string }[]
  history: { id: number; request_id: string; amount: string; doc_number: string; entry_date: string; known_on: string; reason: string; reversed_on: string | null; journal_entry_id: number | null; reversal_entry_id: number | null }[]
}
interface Preview {
  preview_hash: string
  parts: { line_id: number; doc_number: string; stock: string; expense: string; eligible_basis: string; amount: string; breakdown: StockDatedCostPart[] }[]
}
const props = defineProps<{ invoiceId: number; canWrite: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { blockDemoMutation } = useDemoMode()
const base = '/purchase-invoices/' + props.invoiceId + '/stock-price-credits'
const detail = ref<Detail>()
const busy = ref(false)
const error = ref('')
const reason = ref('')
const date = ref(appIsoDate())
const known = ref('')
const vatReviewed = ref(false)
const differentMonth = computed(() => !!known.value && !!detail.value?.claim_date &&
  detail.value.claim_date.slice(0, 7) !== known.value.slice(0, 7))
const item = ref<number | null>(null)
const manual = ref(false)
const selected = ref<string[]>([])
const sourceKey = (row: Detail['sources'][number]) => row.purchase_id + ':' + row.id
const amounts = ref<Record<string, string>>({})
const preview = ref<Preview>()
const reversing = ref<string>()
const reverseDate = ref(appIsoDate())
const confirmReverse = ref(false)
const purchases = ref<{value: number; label: string}[]>([])
const options = ref<{value: number; label: string; secondary: string}[]>([])
const line = computed(() => detail.value?.items.find(i => Number(i.id) === item.value))
const choices = computed(() => detail.value?.sources.filter(i => Number(i.stock_item_id) === Number(line.value?.stock_item_id)
  && Number(i.vat_rate_snapshot) === Number(line.value?.vat_rate_snapshot)) ?? [])
const money = (amount: string) => formatMoney(Number(amount), 'CZK')
let key = ''
let generation = 0

async function search(q: string) {
  const request = ++generation
  if (q.trim().length < 2) { options.value = []; return }
  try {
    const result = await purchaseInvoicesApi.listGrouped({ q, booked: '1', document_kind: ['invoice', 'receipt'], per_page: 15 })
    if (request === generation) options.value = result.data.flatMap(group => group.invoices).map(row => ({
      value: Number(row.id), label: row.vendor_invoice_number || row.varsymbol || row.vendor_company_name || String(row.id),
      secondary: [row.vendor_company_name, row.issue_date].filter(Boolean).join(' · '),
    }))
  } catch (e) { if (request === generation) error.value = apiErrorMessage(e) }
}
function choose(id: number | null) {
  const option = options.value.find(o => o.value === id)
  if (!option || purchases.value.some(p => p.value === id)) return
  purchases.value.push(option)
  void load()
}
async function load() {
  error.value = ''
  busy.value = true
  selected.value = []
  vatReviewed.value = false
  preview.value = undefined
  try {
    const result = await api.get<Detail>(base, { params: { purchase_ids: purchases.value.map(p => p.value).join(',') } })
    detail.value = result.data
    item.value = result.data.items.length ? Number(result.data.items[0]!.id) : null
  } catch (e) { detail.value = undefined; error.value = apiErrorMessage(e) }
  finally { busy.value = false }
}
onMounted(load)
watch(item, () => { selected.value = []; amounts.value = {} })
watch(known, () => { vatReviewed.value = false })
watch([selected, amounts, manual, known, date, item, reason], () => { preview.value = undefined; key = '' }, { deep: true })

async function submit() {
  if (!props.canWrite || busy.value || !selected.value.length || (preview.value && blockDemoMutation())) return
  busy.value = true
  error.value = ''
  const parts = choices.value.filter(row => selected.value.includes(sourceKey(row))).map(row => ({
    purchase_id: Number(row.purchase_id), line_id: Number(row.id),
    amount: manual.value ? (amounts.value[sourceKey(row)] ?? '').replace(',', '.') : undefined,
  }))
  const payload = { credit_item_id: item.value, parts, entry_date: date.value, known_on: known.value,
    purchase_ids: detail.value?.purchases, reason: reason.value.trim() }
  try {
    if (!preview.value) {
      preview.value = (await api.post<Preview>(base + '/preview', payload)).data
      key = crypto.randomUUID()
    } else {
      await api.post(base + '/confirm', { ...payload, request_id: key, vat_reviewed: vatReviewed.value, preview_hash: preview.value.preview_hash })
      reason.value = ''
      await load()
      emit('changed')
    }
  } catch (e) {
    if ((e as any)?.response?.status === 409) preview.value = undefined
    error.value = apiErrorMessage(e)
  } finally { busy.value = false }
}

async function reverse() {
  if (!props.canWrite || !reversing.value || busy.value || blockDemoMutation()) return
  busy.value = true
  confirmReverse.value = false
  try {
    await api.post(base + '/reverse', { entry_date: reverseDate.value, request_id: reversing.value })
    reversing.value = undefined
    await load()
    emit('changed')
  } catch (e) { error.value = apiErrorMessage(e) }
  finally { busy.value = false }
}
</script>

<template>
  <div class="space-y-3 pt-3" data-test="stock-price-credit">
    <p>{{ t('stock.price_credit.hint') }}</p>
    <p v-if="error" role="alert" class="text-danger-700">{{ error }}</p>
    <p v-if="busy" role="status">{{ t('common.loading') }}</p>
    <form v-if="canWrite && detail?.items.length" @submit.prevent="submit">
      <fieldset :disabled="busy" class="grid min-w-0 gap-3 sm:grid-cols-2">
        <label class="grid min-w-0 gap-1 sm:col-span-2">{{ t('stock.return_match.item') }}
          <select v-model="item" required class="form-select min-w-0">
            <option v-for="i in detail.items" :key="i.id" :value="Number(i.id)">{{ i.description }} · {{ money(i.amount) }}</option>
          </select>
        </label>
        <div v-if="!detail.parent_id" class="space-y-2 sm:col-span-2">
          <SearchableSelect :key="purchases.length" :model-value="null" :options="options"
            :placeholder="t('stock.landed_source.invoice_search')" :aria-label="t('stock.landed_source.invoice')"
            remote teleport :disabled="busy" @search="search" @update:model-value="choose" />
          <div class="flex flex-wrap gap-2">
            <button v-for="(p, index) in purchases" :key="p.value" type="button" :class="btnOutlineSm('neutral')"
              @click="purchases.splice(index, 1); load()"><TabIcon name="x" />{{ p.label }}</button>
          </div>
        </div>
        <div class="space-y-2 sm:col-span-2">
          <p v-if="!choices.length" class="text-neutral-600">{{ t('stock.price_credit.empty') }}</p>
          <label v-else class="flex items-center gap-2"><input v-model="manual" type="checkbox" />{{ t('stock.price_credit.manual') }}</label>
          <div v-for="row in choices" :key="row.purchase_id + ':' + row.id" class="flex flex-wrap items-center gap-2">
            <label class="flex items-center gap-2">
              <input v-model="selected" type="checkbox" :value="sourceKey(row)" />
              {{ row.doc_number }} · #{{ row.line_no }} · {{ t('stock.price_credit.invoice') }} #{{ row.purchase_id }} · {{ money(row.available) }}
            </label>
            <input v-if="manual && selected.includes(sourceKey(row))" v-model="amounts[sourceKey(row)]" class="form-input w-32" required inputmode="decimal"
              pattern="[0-9]+([.,][0-9]{1,2})?" :aria-label="t('stock.price_credit.manual')" />
          </div>
        </div>
        <label class="grid justify-items-start gap-1">{{ t('stock.price_credit.known') }}
          <DateInput v-model="known" required class="form-input" />
        </label>
        <label class="grid justify-items-start gap-1">{{ t('stock.return_match.date') }}
          <DateInput v-model="date" :min="known" required class="form-input" />
        </label>
        <p v-if="detail.claim_date" class="sm:col-span-2" :class="{ 'text-warning-800': known !== detail.claim_date }">
          {{ t('stock.price_credit.claim', { date: formatDate(detail.claim_date) }) }}
        </p>
        <label class="grid min-w-0 gap-1 sm:col-span-2">{{ t('stock.price_credit.reason') }}
          <input v-model="reason" class="form-input" required minlength="10" maxlength="500" />
        </label>
        <div v-if="preview" class="min-w-0 space-y-3 rounded-md bg-neutral-50 p-3 sm:col-span-2" role="status">
          <label v-if="differentMonth" class="flex items-start gap-2 text-warning-800">
            <input v-model="vatReviewed" type="checkbox" required />
            {{ t('stock.price_credit.review_vat') }}
          </label>
          <div v-for="part in preview.parts" :key="part.line_id">
            <p class="font-medium">{{ part.doc_number }} · {{ t('stock.price_credit.split', { stock: money(part.stock), expense: money(part.expense) }) }}</p>
            <p v-if="part.eligible_basis">{{ t('stock.price_credit.eligible_basis', { basis: money(part.eligible_basis), amount: money(part.amount) }) }}</p>
            <StockDatedCostBreakdown :parts="part.breakdown" />
          </div>
        </div>
        <div><button type="submit" :class="btnFilledSm('primary')" :disabled="!selected.length || busy">
          <TabIcon :name="preview ? 'check' : 'search'" />{{ t(preview ? 'stock.return_match.confirm' : 'stock.analytics.preview') }}
        </button></div>
      </fieldset>
    </form>
    <article v-for="row in detail?.history" :key="row.id" class="space-y-2 border-t border-neutral-200 pt-3">
      <p>{{ row.doc_number }} · {{ formatDate(row.entry_date) }} · {{ money(row.amount) }} · {{ row.reason }}</p>
      <p>{{ t('stock.price_credit.known') }} · {{ formatDate(row.known_on) }}</p>
      <div class="flex flex-wrap items-center gap-3">
        <RouterLink v-for="entry in [row.journal_entry_id, row.reversal_entry_id].filter(Boolean)" :key="String(entry)"
          :to="{ name: 'accounting-journal', query: { entry_id: entry } }" class="text-primary-700 underline">
          {{ t('stock.acquisition.entry') }} #{{ entry }}
        </RouterLink>
        <span v-if="row.reversed_on">{{ t('stock.return_match.reversed', { date: formatDate(row.reversed_on) }) }}</span>
        <button v-else-if="canWrite && reversing !== row.request_id" :class="btnOutlineSm('danger')" :disabled="busy"
          @click="reversing = row.request_id; reverseDate = [appIsoDate(), row.entry_date].sort()[1]!">
          <TabIcon name="x" /> {{ t('stock.return_match.reverse') }}
        </button>
      </div>
    </article>
    <div v-if="reversing" class="flex flex-wrap items-end gap-3">
      <label class="grid gap-1">{{ t('stock.return_match.reverse_date') }}<DateInput v-model="reverseDate" class="form-input" /></label>
      <button :class="btnFilledSm('danger')" :disabled="busy || !reverseDate" @click="confirmReverse = true">
        <TabIcon name="check" />{{ t('stock.return_match.reverse') }}
      </button>
    </div>
    <ConfirmDialog v-if="confirmReverse" :title="t('stock.return_match.reverse')" :message="t('stock.price_credit.undo')"
      :confirm-label="t('stock.return_match.reverse')" :busy="busy" @confirm="reverse" @cancel="confirmReverse = false" />
  </div>
</template>
