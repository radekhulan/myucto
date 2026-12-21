<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '@/api/client'
import { apiErrorMessage } from '@/api/errors'
import { formatDate, formatMoney, formatNumber } from '@/composables/useFormat'
import { useDemoMode } from '@/composables/useDemoMode'
import { appIsoDate } from '@/utils/date'
import { btnFilledSm, btnOutlineSm } from '@/components/ui/buttonStyles'
import TabIcon from '@/components/ui/TabIcon.vue'
import DateInput from '@/components/ui/DateInput.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import StockPriceCreditPanel from './StockPriceCreditPanel.vue'
import LocalTabs from '@/components/ui/LocalTabs.vue'

interface Line {
  id: number
  stock_item_id: number
  remaining_qty: string
  remaining_value: string
}
interface Amounts { stock_amount: string; credit_amount: string; difference: string }
interface Match extends Amounts {
  partner_evidence?: string | null
  id: number
  stock_document_id: number
  doc_number: string
  quantity: string
  entry_date: string
  journal_entry_id: number | null
  reversal_entry_id: number | null
  reversed_on: string | null
}
interface Detail {
  enabled: boolean
  credit_entry_date: string | null
  items: (Line & { description: string })[]
  returns: (Line & { partner_name?: string | null; doc_number: string; name: string; doc_date: string })[]
  matches: Match[]
}
interface Preview extends Amounts {
  preview_hash: string
  lines: { account_code: string; side: 'debit' | 'credit'; amount: string }[]
}

const props = defineProps<{ invoiceId: number; canWrite: boolean }>()
const { t } = useI18n()
const { blockDemoMutation } = useDemoMode()
const path = computed(() => `/purchase-invoices/${props.invoiceId}/stock-return-matches`)
const detail = ref<Detail>()
const busy = ref(false)
const error = ref('')
const evidence = ref('')
const tab = ref<'link' | 'history' | 'price'>('link')
const number = ref('')
const searched = ref(false)
const item = ref<number | null>(null)
const source = ref<number | null>(null)
const quantity = ref('')
const date = ref('')
const preview = ref<Preview>()
const reversing = ref<Match>()
const reverseDate = ref('')
const confirmReverse = ref(false)
const invoiceLine = computed(() => detail.value?.items.find(i => Number(i.id) === item.value))
const choices = computed(() => detail.value?.returns.filter(r => Number(r.stock_item_id) === Number(invoiceLine.value?.stock_item_id)) ?? [])
const returnLine = computed(() => choices.value.find(r => Number(r.id) === source.value))
const minimum = computed(() => [detail.value?.credit_entry_date ?? '', returnLine.value?.doc_date ?? ''].sort().at(-1)!)
const tabs = computed(() => [
  ...(props.canWrite && detail.value?.enabled && detail.value.items.length ? [{ key: 'link', label: t('stock.return_match.link'), icon: 'box' } as const] : []),
  ...(detail.value?.enabled ? [{ key: 'price', label: t('stock.price_credit.title'), icon: 'coin' } as const] : []),
  { key: 'history', label: t('stock.return_match.history'), icon: 'book' },
] as const)
let requestId = ''
let generation = 0

function amounts(row: Amounts) {
  return t('stock.return_match.amounts', {
    stock: formatMoney(Number(row.stock_amount), 'CZK'), credit: formatMoney(Number(row.credit_amount), 'CZK'),
    difference: formatMoney(Number(row.difference), 'CZK'),
  })
}

async function load(search = false) {
  const request = ++generation
  error.value = ''
  busy.value = true
  source.value = null
  try {
    const { data } = await api.get<Detail>(path.value, { params: { return_number: search ? number.value.trim() : '' } })
    if (request !== generation) return
    detail.value = data
    searched.value = search
    if (!data.enabled || (tab.value === 'link' && (!props.canWrite || !data.items.length))) tab.value = data.enabled && !data.items.length ? 'price' : 'history'
  } catch (e) {
    if (request === generation) error.value = apiErrorMessage(e)
  } finally {
    if (request === generation) busy.value = false
  }
}

watch(() => props.invoiceId, () => {
  detail.value = undefined
  item.value = null
  number.value = ''
  tab.value = 'link'
  reversing.value = undefined
  confirmReverse.value = false
  void load()
}, { immediate: true })
watch([number, item], () => { source.value = null; searched.value = false })
watch(source, () => {
  evidence.value = ''
  const line = returnLine.value
  quantity.value = line && invoiceLine.value ? String(Math.min(Number(line.remaining_qty), Number(invoiceLine.value.remaining_qty))) : ''
  date.value = line ? minimum.value : ''
})
watch([source, item, quantity, date, evidence], () => { preview.value = undefined; requestId = '' })

async function submit() {
  if (busy.value || !props.canWrite || !invoiceLine.value || !returnLine.value || !date.value || !quantity.value) return
  const destination = path.value
  const payload = { purchase_invoice_item_id: item.value, stock_document_line_id: source.value, quantity: quantity.value.replace(',', '.'), entry_date: date.value, partner_evidence: evidence.value.trim() || undefined }
  busy.value = true
  error.value = ''
  try {
    if (!preview.value) {
      const result = await api.post<Preview>(destination + '/preview', payload)
      if (destination === path.value) preview.value = result.data
      return
    }
    if (blockDemoMutation()) return
    requestId ||= crypto.randomUUID()
    await api.post(destination, { ...payload, preview_hash: preview.value.preview_hash, request_id: requestId })
    if (destination !== path.value) return
    tab.value = 'history'
    item.value = null
    number.value = ''
    await load()
  } catch (e) {
    if (destination !== path.value) return
    if ((e as any)?.response?.status === 409) preview.value = undefined
    error.value = apiErrorMessage(e)
  } finally {
    if (destination === path.value) busy.value = false
  }
}

async function reverse() {
  if (!props.canWrite || busy.value || !reversing.value || !reverseDate.value || blockDemoMutation()) return
  const destination = path.value
  busy.value = true
  error.value = ''
  try {
    await api.delete(destination + '/' + reversing.value.id, { data: { entry_date: reverseDate.value } })
    if (destination !== path.value) return
    reversing.value = undefined
    await load()
  } catch (e) {
    if (destination === path.value) error.value = apiErrorMessage(e)
  } finally {
    if (destination === path.value) { busy.value = false; confirmReverse.value = false }
  }
}
</script>

<template>
  <section v-if="detail?.enabled || detail?.matches.length || error" data-test="stock-return-matching" class="mt-4 space-y-3 rounded-lg border border-neutral-200 bg-surface p-5 text-sm shadow-sm">
    <h3 class="font-semibold">{{ t('stock.return_match.title') }}</h3>
    <p v-if="error" role="alert" class="text-danger-700">{{ error }}</p>
    <LocalTabs v-if="detail && (detail.enabled || detail.matches.length)" v-model="tab" :items="tabs" :label="t('stock.return_match.title')">
      <form v-if="tab === 'link' && canWrite && detail.enabled" @submit.prevent="submit">
        <fieldset :disabled="busy" class="grid min-w-0 gap-3 pt-3 sm:grid-cols-2">
          <label class="grid min-w-0 gap-1">
            {{ t('stock.return_match.item') }}
            <select v-model="item" required class="form-select min-w-0">
              <option :value="null" disabled>{{ t('stock.purchase_match.choose') }}</option>
              <option v-for="i in detail.items" :key="i.id" :value="Number(i.id)">
                {{ i.description }} · {{ formatNumber(Number(i.remaining_qty), { maximumFractionDigits: 3 }) }} · {{ formatMoney(Number(i.remaining_value), 'CZK') }}
              </option>
            </select>
          </label>
          <div class="flex flex-wrap items-end gap-2">
            <label class="grid min-w-0 flex-1 gap-1">
              {{ t('stock.return_match.number') }}
              <input v-model="number" maxlength="30" class="form-input min-w-0" @keydown.enter.prevent="load(true)" />
            </label>
            <button type="button" :class="btnOutlineSm('neutral')" :disabled="!item || !number.trim()" @click="load(true)">
              <TabIcon name="search" /> {{ t('stock.purchase_match.search') }}
            </button>
          </div>
          <p v-if="searched && !choices.length" class="sm:col-span-2">{{ t('stock.return_match.empty') }}</p>
          <label v-if="searched && choices.length" class="grid min-w-0 gap-1 sm:col-span-2">
            {{ t('stock.return_match.source') }}
            <select v-model="source" required class="form-select min-w-0">
              <option :value="null" disabled>{{ t('stock.purchase_match.choose') }}</option>
              <option v-for="r in choices" :key="r.id" :value="Number(r.id)">
                {{ r.doc_number }} {{ r.partner_name }} · {{ formatDate(r.doc_date) }} · {{ r.name }} · {{ formatNumber(Number(r.remaining_qty), { maximumFractionDigits: 3 }) }} · {{ formatMoney(Number(r.remaining_value), 'CZK') }}
              </option>
            </select>
          </label>
          <template v-if="returnLine">
            <label class="grid gap-1 sm:col-span-2">{{ t('stock.price_credit.partner') }}
              <input v-model="evidence" class="form-input" maxlength="500" />
            </label>
            <label class="grid gap-1">
              {{ t('stock.purchase_match.quantity') }}
              <input v-model="quantity" class="form-input" inputmode="decimal" pattern="[0-9]+([.,][0-9]{1,3})?" required />
            </label>
            <label class="grid justify-items-start gap-1">
              {{ t('stock.return_match.date') }}
              <DateInput v-model="date" :min="minimum" required class="form-input" />
            </label>
            <div v-if="preview" class="space-y-1 rounded-md bg-neutral-50 p-3 sm:col-span-2" role="status">
              <p class="font-medium">{{ amounts(preview) }}</p>
              <p v-for="(line, idx) in preview.lines" :key="idx" class="tabular-nums">
                {{ t(`stock.analytics.side.${line.side}`) }} {{ line.account_code }} · {{ formatMoney(Number(line.amount), 'CZK') }}
              </p>
              <p v-if="!preview.lines.length">{{ t('stock.return_match.no_posting') }}</p>
            </div>
            <div><button type="submit" :class="btnFilledSm('primary')" :disabled="busy || !quantity || !date">
              <TabIcon :name="preview ? 'check' : 'search'" />
              {{ t(preview ? 'stock.return_match.confirm' : 'stock.analytics.preview') }}
            </button></div>
          </template>
        </fieldset>
      </form>
      <StockPriceCreditPanel v-else-if="tab === 'price'" :key="invoiceId" :invoice-id="invoiceId" :can-write="canWrite" @changed="load()" />
      <div v-else class="divide-y divide-neutral-200">
        <p v-if="!detail.matches.length" class="py-3 text-neutral-500">{{ t('stock.return_match.no_history') }}</p>
        <article v-for="row in detail.matches" :key="row.id" class="space-y-2 py-3">
          <RouterLink :to="`/stock/documents/${row.stock_document_id}`" class="font-medium text-primary-700 underline">{{ row.doc_number }}</RouterLink>
          <p>{{ formatDate(row.entry_date) }} · {{ formatNumber(Number(row.quantity), { maximumFractionDigits: 3 }) }} · {{ amounts(row) }}</p>
          <p v-if="row.partner_evidence">{{ row.partner_evidence }}</p>
          <div v-if="row.journal_entry_id" class="flex flex-wrap gap-3">
            <RouterLink v-for="entry in [row.journal_entry_id, row.reversal_entry_id].filter(Boolean)" :key="String(entry)"
              :to="{ name: 'accounting-journal', query: { entry_id: entry } }" class="text-primary-700 underline">
              {{ t('stock.acquisition.entry') }} #{{ entry }}
            </RouterLink>
          </div>
          <p v-if="row.reversed_on">{{ t('stock.return_match.reversed', { date: formatDate(row.reversed_on) }) }}</p>
          <template v-else-if="canWrite">
            <button v-if="reversing?.id !== row.id" type="button" :disabled="busy" :class="btnOutlineSm('danger')"
              @click="reversing = row; reverseDate = appIsoDate() < row.entry_date ? row.entry_date : appIsoDate()">
              <TabIcon name="x" /> {{ t('stock.purchase_match.unlink') }}
            </button>
            <div v-else class="flex flex-wrap items-end gap-2">
              <label class="grid gap-1">{{ t('stock.return_match.reverse_date') }}
                <DateInput v-model="reverseDate" :min="row.entry_date" :disabled="busy" class="form-input" />
              </label>
              <button type="button" :disabled="busy || !reverseDate" :class="btnOutlineSm('danger')" @click="confirmReverse = true">
                <TabIcon name="check" /> {{ t('stock.return_match.reverse') }}
              </button>
              <button type="button" :disabled="busy" :class="btnOutlineSm('neutral')" @click="reversing = undefined">
                <TabIcon name="x" /> {{ t('common.cancel') }}
              </button>
            </div>
          </template>
        </article>
      </div>
    </LocalTabs>
    <ConfirmDialog v-if="confirmReverse && reversing" :title="t('stock.return_match.reverse')"
      :message="t('stock.return_match.question', { number: reversing.doc_number, date: formatDate(reverseDate) })"
      :confirm-label="t('stock.return_match.reverse')" :busy="busy" @confirm="reverse" @cancel="confirmReverse = false" />
  </section>
</template>
