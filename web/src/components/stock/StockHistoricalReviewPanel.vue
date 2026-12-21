<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { epoSubmissionsApi, type TaxSubmission } from '@/api/epoSubmissions'
import { useAuthStore } from '@/stores/auth'
import { api } from '@/api/client'
import { apiErrorMessage } from '@/api/errors'
import { formatMoney, formatDate, formatNumber } from '@/composables/useFormat'
import { appIsoDate } from '@/utils/date'
import type { StockDatedCostPart } from '@/api/stock'
import { btnOutlineSm } from '@/components/ui/buttonStyles'
import TabIcon from '@/components/ui/TabIcon.vue'
import DateInput from '@/components/ui/DateInput.vue'
import LocalTabs from '@/components/ui/LocalTabs.vue'
import StockDatedCostBreakdown from './StockDatedCostBreakdown.vue'
import { buildCsv, csvAmount, downloadCsv } from '@/utils/bulkJobCsv'

interface Row {
  id: number; on_date: string; document_id?: number; invoice_id?: number; doc_number: string; journal_entry_id?: number
  amount: string; name?: string; base_quantity?: string; received_quantity?: string; current_quantity?: string
  assessment_id?: number; nondeductible?: string; vat_amount?: string; traced?: number
}
interface Compare {
  state: 'traced' | 'manual' | 'estimate'
  parts?: StockDatedCostPart[]
  actual?: string; expected?: string; difference?: string
  targets?: { kind: string; purpose: string | null; document_id: number | null; amount: string }[]
}

const props = defineProps<{ initialDate?: string; tax?: boolean }>()
const { t } = useI18n()
const auth = useAuthStore()
const filings = ref<TaxSubmission[]>([])
const filingError = ref('')
const reason = ref('')
const kind = ref<'cost' | 'units' | 'tax'>('cost')
const tabs = computed(() => (['cost', 'units', 'tax'] as const).filter(key => key !== 'tax' || props.tax).map(key => ({ key, icon: ({ cost: 'chart', units: 'table', tax: 'search' } as const)[key], label: t('stock.purchase_review.' + key) })))
const date = ref(props.initialDate || appIsoDate())
const rows = ref<Row[]>([])
const page = ref(1)
const more = ref(false)
const busy = ref(false)
const error = ref('')
const shown = ref<number>()
const result = ref<Compare>()
const checked = ref(false)
let generation = 0
const money = (amount?: string) => formatMoney(Number(amount ?? 0), 'CZK')
const qty = (amount?: string) => formatNumber(Number(amount ?? 0), { maximumFractionDigits: 3 })

function related(on: string) {
  const month = Number(on.slice(5, 7))
  return filings.value.filter(f => (!f.period_month || Number(f.period_month) === month)
    && (!f.period_quarter || Number(f.period_quarter) === Math.ceil(month / 3)))
}

let filingRequest = 0
watch(() => date.value.slice(0, 4), async year => {
  const token = ++filingRequest
  filings.value = []
  filingError.value = ''
  if (!/^\d{4}$/.test(year) || !(auth.canRead('reports') || auth.canRead('reports.submissions'))) return
  const list: TaxSubmission[] = []
  try {
    let offset = 0
    while (true) {
      const result = await epoSubmissionsApi.list({ scope: 'tax', q: year, limit: 100, offset })
      if (token !== filingRequest) return
      list.push(...result.data.filter(s => Number(s.period_year) === Number(year)
        && ['dphdp3', 'dppdp9', 'dpfdp5', 'dpfdp7'].includes(s.form_code) && ['submitted', 'accepted'].includes(s.status)))
      offset += result.data.length
      if (offset >= result.meta.total || !result.data.length) break
    }
    filings.value = list
  } catch (e) { if (token === filingRequest) filingError.value = apiErrorMessage(e) }
}, { immediate: true })

async function load(id?: number) {
  const request = ++generation
  error.value = ''
  shown.value = id
  checked.value = false
  reason.value = ''
  result.value = undefined
  if (!id) { rows.value = []; more.value = false }
  busy.value = true
  try {
    const { data } = await api.get('/stock/acquisition-review', { params: {
      date: date.value, kind: kind.value, page: page.value, adjustment_id: id,
    } })
    if (request !== generation) return
    if (id) result.value = data
    else { rows.value = data.items; more.value = data.has_more }
  } catch (e) { if (request === generation) error.value = apiErrorMessage(e) }
  finally { if (request === generation) busy.value = false }
}
watch([kind, date], () => { page.value = 1; void load() }, { immediate: true })
function proposal(id: number) {
  if (!checked.value || reason.value.trim().length < 10 || result.value?.state !== 'estimate') return
  const r = result.value
  const row = rows.value.find(r => r.id === id)
  if (!row) return
  downloadCsv('kontrola-' + id + '-' + date.value + '.csv', buildCsv(
    ['ID', t('stock.purchase_review.as_of'), t('stock.purchase_review.actual'), t('stock.purchase_review.expected'), t('stock.purchase_review.difference'), t('stock.purchase_review.reason'), t('stock.purchase_review.filings')],
    [[id, date.value, csvAmount(Number(r.actual)), csvAmount(Number(r.expected)), csvAmount(Number(r.difference)), reason.value.trim().replace(/^[=+@-]/, "'$&"), related(row.on_date).map(f => f.form_code + ' #' + f.id).join(', ')]],
  ))
}
</script>

<template>
  <div class="space-y-3 text-sm" data-test="acquisition-review">
    <p>{{ t('stock.purchase_review.hint') }}</p>
    <div class="flex flex-wrap items-end gap-3">
      <label class="grid gap-1">{{ t('stock.purchase_review.as_of') }}<DateInput v-model="date" class="form-input" required /></label>
      <button :disabled="busy" :class="btnOutlineSm('neutral')" @click="load()"><TabIcon name="search" />{{ t('stock.purchase_match.search') }}</button>
    </div>
    <LocalTabs v-model="kind" :items="tabs" :label="t('stock.purchase_review.title')">
      <p class="py-3 text-neutral-600">{{ t('stock.purchase_review.hint_' + kind) }}</p>
      <p v-if="filingError" role="alert" class="text-warning-800">{{ t('stock.purchase_review.filings') }} · {{ filingError }}</p>
      <p v-if="error" role="alert" class="text-danger-700">{{ error }}</p>
      <p v-if="busy" role="status">{{ t('common.loading') }}</p>
      <p v-else-if="!rows.length && !error">{{ t('stock.purchase_review.empty') }}</p>
      <article v-for="row in rows" :key="row.id" class="space-y-2 border-b border-neutral-200 py-3">
        <div class="flex flex-wrap items-center gap-3">
          <RouterLink class="text-primary-700 underline" :to="{ name: row.document_id ? 'stock-document-detail' : 'purchase-invoice-detail', params: { id: row.document_id || row.invoice_id } }">
            {{ row.doc_number || row.invoice_id }}
          </RouterLink>
          <span>{{ formatDate(row.on_date) }} · {{ money(row.amount) }}</span>
          <RouterLink v-if="row.journal_entry_id" :to="{ name: 'accounting-journal', query: { entry_id: row.journal_entry_id } }" class="text-primary-700 underline">
            {{ t('stock.acquisition.entry') }} #{{ row.journal_entry_id }}
          </RouterLink>
          <button v-if="kind === 'cost'" :class="btnOutlineSm('neutral')" :disabled="busy" @click="load(row.id)">
            <TabIcon name="search" />{{ t(row.traced ? 'stock.purchase_review.traced' : 'stock.purchase_review.compare') }}
          </button>
        </div>
        <div v-if="related(row.on_date).length" class="flex flex-wrap gap-2">
          {{ t('stock.purchase_review.filings') }}
          <RouterLink v-for="f in related(row.on_date)" :key="f.id" :to="{ name: 'reports-submissions', query: { submission_id: f.id } }" class="text-primary-700 underline">
            {{ f.form_code.toUpperCase() }} #{{ f.id }}
          </RouterLink>
        </div>
        <p v-if="kind === 'units'">{{ row.name }} · {{ t('stock.purchase_review.unit_values', { base: qty(row.base_quantity), current: qty(row.current_quantity), received: qty(row.received_quantity) }) }}</p>
        <p v-if="kind === 'tax'" :class="{ 'text-warning-800': !row.assessment_id }">{{ row.assessment_id
          ? t('stock.purchase_review.tax_values', { cost: money(row.nondeductible), vat: money(row.vat_amount) })
          : t('stock.purchase_review.unassessed') }}</p>
        <template v-if="shown === row.id && result">
          <StockDatedCostBreakdown v-if="result.parts" :parts="result.parts" />
          <p v-else-if="result.state === 'manual'">{{ t('stock.purchase_review.manual') }}</p>
          <div v-else class="grid gap-2 rounded-md bg-neutral-50 p-3">
            <strong>{{ t('stock.purchase_review.actual') }} {{ money(result.actual) }} · {{ t('stock.purchase_review.expected') }} {{ money(result.expected) }} · {{ t('stock.purchase_review.difference') }} {{ money(result.difference) }}</strong>
            <p v-for="(target, i) in result.targets" :key="i">
              <RouterLink v-if="target.document_id" class="text-primary-700 underline" :to="{ name: 'stock-document-detail', params: { id: target.document_id } }">#{{ target.document_id }}</RouterLink>
              {{ target.kind === 'expense' && target.purpose ? t('stock.perpetual.purposes.' + target.purpose) : t('stock.purchase_match.breakdown.' + target.kind) }} · {{ money(target.amount) }}
            </p>
            <label class="grid gap-1">{{ t('stock.purchase_review.reason') }}<input v-model="reason" class="form-input" maxlength="500" @input="checked = false" /></label>
            <label><input v-model="checked" type="checkbox" /> {{ t('stock.purchase_review.check') }}</label>
            <div><button :disabled="!checked || reason.trim().length < 10" :class="btnOutlineSm('neutral')" @click="proposal(row.id)"><TabIcon name="download" /> {{ t('stock.purchase_review.proposal') }}</button></div>
          </div>
        </template>
      </article>
      <div v-if="more || page > 1" class="flex flex-wrap gap-3 py-3">
        <button :class="btnOutlineSm('neutral')" :disabled="busy || page === 1" @click="page--; load()"><TabIcon name="search" />{{ t('stock.purchase_review.prev') }}</button>
        <span>{{ page }}</span>
        <button :class="btnOutlineSm('neutral')" :disabled="busy || !more" @click="page++; load()"><TabIcon name="search" />{{ t('stock.purchase_review.next') }}</button>
      </div>
    </LocalTabs>
  </div>
</template>
