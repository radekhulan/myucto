<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import {
  stockAcquisitionApi, type AcquisitionDetail, type AcquisitionOverview, type AcquisitionQuote, type AcquisitionSource,
} from '@/api/stockAcquisition'
import { apiErrorMessage } from '@/api/errors'
import { formatDate, formatMoney, formatNumber } from '@/composables/useFormat'
import { btnFilledSm, btnOutlineSm } from '@/components/ui/buttonStyles'
import TabIcon from '@/components/ui/TabIcon.vue'
import DateInput from '@/components/ui/DateInput.vue'
import StockAcquisitionReviewPanel from '@/components/stock/StockAcquisitionReviewPanel.vue'

const props = defineProps<{ date: string; view: 'sources' | 'cases'; settlements?: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const auth = useAuthStore()
const { t } = useI18n()
const data = ref<AcquisitionOverview>()
const detail = ref<AcquisitionDetail>()
const detailPanel = ref<HTMLElement>()
const proposal = ref<AcquisitionQuote>()
const page = ref(1)
const busy = ref(false)
const error = ref('')
const quantity = ref('')
const evidence = ref('')
const expected = ref('')
const responsible = ref<number | ''>('')
const adoption = ref<number | ''>('')
const reversalDate = ref('')
const pendingReversal = ref<number | 'case' | null>(null)
let generation = 0

const canWrite = computed(() => auth.canWrite('accounting.journal.post'))
const decisionPeriod = computed(() => detail.value?.decision_period)
const cannotPost = computed(() => decisionPeriod.value && (decisionPeriod.value.status !== 'open' || decisionPeriod.value.locked))
const canCreate = computed(() => props.settlements === true && !!data.value?.new_cases_enabled && canWrite.value)
const amountProposed = computed(() => {
  const available = Number(proposal.value?.available_quantity)
  const amount = Number(proposal.value?.available_amount)
  const approved = Number(quantity.value)
  return available > 0 && approved > 0 && approved <= available
    ? Math.round(amount * approved / available * 100) / 100
    : null
})

function quantityText(value: string) {
  return formatNumber(Number(value), { maximumFractionDigits: 3 })
}

function accounts(kind: AcquisitionSource['kind'], acquisition: string, settlement: string) {
  return kind === 'transit' ? { debit: settlement, credit: acquisition } : { debit: acquisition, credit: settlement }
}

async function load() {
  const current = ++generation
  error.value = ''
  busy.value = true
  try {
    const next = await stockAcquisitionApi.overview(props.date, page.value)
    if (generation === current) data.value = next
  } catch (e) {
    if (generation === current) error.value = apiErrorMessage(e)
  } finally {
    if (generation === current) busy.value = false
  }
}

async function propose(source: AcquisitionSource) {
  const current = ++generation
  error.value = ''
  busy.value = true
  proposal.value = undefined
  detail.value = undefined
  try {
    const quote = await stockAcquisitionApi.quote(source.kind, Number(source.line_id), props.date)
    if (generation !== current) return
    proposal.value = quote
    quantity.value = quote.quantity
    evidence.value = ''
    expected.value = quote.expected_on && quote.expected_on >= props.date ? quote.expected_on : ''
    responsible.value = ''
  } catch (e) {
    if (generation === current) error.value = apiErrorMessage(e)
  } finally {
    if (generation === current) busy.value = false
  }
}

async function showCase(id: number) {
  const current = ++generation
  detail.value = undefined
  proposal.value = undefined
  adoption.value = ''
  pendingReversal.value = null
  reversalDate.value = props.date
  error.value = ''
  busy.value = true
  try {
    const result = await stockAcquisitionApi.detail(id, props.date)
    if (generation !== current) return
    detail.value = result
    if (result.case.status === 'draft') {
      const row = result.case.purchase_invoice_item_id ?? result.case.stock_document_line_id
      if (row !== null) {
        const quote = await stockAcquisitionApi.quote(result.case.kind, Number(row), result.case.decision_on, result.case.quantity)
        if (generation === current) proposal.value = quote
      }
    }
  } catch (e) {
    if (generation === current) error.value = apiErrorMessage(e)
  } finally {
    if (generation === current) busy.value = false
  }
}

async function save() {
  const plan = proposal.value
  if (!plan || amountProposed.value === null || !evidence.value.trim()) return
  const created = await act(() => stockAcquisitionApi.save({
    kind: plan.kind, line_id: Number(plan.line_id), date: props.date, quantity: String(quantity.value),
    evidence: evidence.value.trim(), expected_on: expected.value || undefined,
    responsible_user_id: responsible.value || undefined,
  }))
  if (created) {
    emit('changed')
    await load()
    await showCase(Number(created.id))
    await nextTick()
    detailPanel.value?.focus()
  }
}

async function mutate(id: number, work: () => Promise<unknown>) {
  const result = await act(work)
  if (result === undefined) return
  emit('changed')
  await load()
  await showCase(id)
}

async function act<T>(work: () => Promise<T>): Promise<T | undefined> {
  if (busy.value) return undefined
  error.value = ''
  busy.value = true
  try {
    return await work()
  } catch (e) {
    error.value = apiErrorMessage(e)
    return undefined
  } finally {
    busy.value = false
  }
}

async function download() {
  await act(() => stockAcquisitionApi.download(props.date))
}

async function confirmCase() {
  const id = Number(detail.value?.case.id)
  if (id) await mutate(id, () => stockAcquisitionApi.confirm(id, adoption.value || undefined))
}

async function release(key: string) {
  const id = Number(detail.value?.case.id)
  const [kind, proofId] = key.split(':')
  if (id && kind && proofId) await mutate(id, () => stockAcquisitionApi.release(id, kind, Number(proofId), props.date))
}

async function cancel() {
  const id = Number(detail.value?.case.id)
  const event = pendingReversal.value
  if (!id || !reversalDate.value || event === null) return
  await mutate(id, () => stockAcquisitionApi.cancel(id, reversalDate.value, event === 'case' ? undefined : event))
}

watch(() => [props.date, props.view], () => {
  data.value = undefined
  detail.value = undefined
  proposal.value = undefined
  pendingReversal.value = null
  page.value = 1
  void load()
}, { immediate: true })
</script>

<template>
  <div class="space-y-4 pt-3" data-test="stock-acquisition-cases">
    <p v-if="busy" role="status" class="text-sm">{{ t('common.loading') }}</p>
    <p v-if="error" role="alert" class="text-danger-600">{{ error }}</p>
    <div v-if="data" class="flex flex-wrap items-center justify-between gap-2">
      <p class="text-sm text-neutral-500">{{ t(view === 'sources' ? 'stock.acquisition.sources_help' : 'stock.acquisition.cases_help') }}</p>
      <button type="button" :class="btnOutlineSm('neutral')" :disabled="busy" @click="download">
        <TabIcon name="download" /> {{ t('stock.acquisition.export') }}
      </button>
    </div>

    <template v-if="view === 'sources' && data">
      <div v-if="data.sources.items.length" class="grid gap-2">
        <div v-for="row in data.sources.items" :key="`${row.kind}-${row.line_id}`"
          class="flex flex-wrap items-center justify-between gap-3 rounded border border-neutral-200 p-3">
          <div class="min-w-0 flex-1">
            <p class="font-medium">{{ row.description }}</p>
            <p class="text-sm text-neutral-600">
              {{ t(`stock.acquisition.${row.kind}`) }} ·
              <RouterLink class="text-primary-700 underline" :to="{
                name: row.kind === 'transit' ? 'purchase-invoice-detail' : 'stock-document-detail',
                params: { id: row.source_document_id },
              }">{{ row.doc_number || row.source_document_id }}</RouterLink>
              <span v-if="row.partner_name"> · {{ row.partner_name }}</span>
              · {{ formatDate(row.source_on) }}
            </p>
            <p class="text-xs text-neutral-500">
              {{ t('stock.acquisition.age', { days: row.age_days }) }}
              <span v-if="row.expected_on"> · {{ t('stock.acquisition.expected') }} {{ formatDate(row.expected_on) }}</span>
              <span v-if="row.responsible_name"> · {{ row.responsible_name }}</span>
              <span v-if="row.currency && row.currency !== 'CZK' && row.exchange_rate"> · {{ row.currency }} · {{ row.exchange_rate }}</span>
            </p>
          </div>
          <div class="space-y-1 text-right tabular-nums">
            <p>{{ quantityText(row.available_quantity) }} {{ row.unit }}</p>
            <p class="font-medium">{{ row.available_amount === null ? t('stock.acquisition.verify_amount') : formatMoney(Number(row.available_amount)) }}</p>
          </div>
          <button v-if="canCreate" type="button" :class="btnOutlineSm('primary')" :disabled="busy" @click="propose(row)">
            <TabIcon name="plus" /> {{ t('stock.acquisition.propose') }}
          </button>
        </div>
      </div>
      <p v-else class="text-sm text-neutral-500">{{ t('stock.acquisition.no_sources') }}</p>
      <form v-if="proposal && !detail" class="grid gap-3 rounded border border-primary-200 p-3" @submit.prevent="save">
        <p class="font-medium">{{ t('stock.acquisition.proposal') }} · {{ proposal.description }}</p>
        <div class="flex flex-wrap items-end gap-3">
          <label class="grid gap-1">
            {{ t('stock.acquisition.quantity') }}
            <input v-model="quantity" type="number" step="0.001" min="0.001" :max="proposal.available_quantity"
              class="form-input w-32" required />
          </label>
          <div class="text-sm tabular-nums">
            {{ t('stock.acquisition.debit_credit', accounts(proposal.kind, proposal.account_code, proposal.settlement_account)) }}
            · {{ amountProposed === null ? '—' : formatMoney(amountProposed) }}
          </div>
          <label class="grid gap-1">
            {{ t('stock.acquisition.expected') }}
            <DateInput v-model="expected" />
          </label>
          <label class="grid min-w-48 gap-1">
            {{ t('stock.acquisition.responsible') }}
            <select v-model="responsible" class="form-select">
              <option value="">{{ t('stock.acquisition.none') }}</option>
              <option v-for="person in data.people" :key="person.id" :value="Number(person.id)">{{ person.name }}</option>
            </select>
          </label>
        </div>
        <label class="grid gap-1">
          {{ t('stock.acquisition.evidence') }}
          <textarea v-model="evidence" class="form-input w-full" rows="2" maxlength="500" required />
        </label>
        <div class="flex flex-wrap gap-2">
          <button type="submit" :class="btnFilledSm('primary')" :disabled="busy || amountProposed === null || !evidence.trim()">
            <TabIcon name="checkCircle" /> {{ t('stock.acquisition.save_draft') }}
          </button>
          <button type="button" :class="btnOutlineSm('neutral')" @click="proposal = undefined">
            <TabIcon name="x" /> {{ t('common.cancel') }}
          </button>
        </div>
      </form>
    </template>

    <template v-if="view === 'cases' && data">
      <div v-for="row in data.cases.items" :key="row.id" class="flex flex-wrap items-center justify-between gap-3 rounded border border-neutral-200 p-3">
        <div>
          <p class="font-medium">{{ t(`stock.acquisition.${row.kind}`) }} · {{ row.item_name }}</p>
          <p class="text-sm text-neutral-600">
            {{ row.document_no }} · {{ formatDate(row.decision_on) }}
            · {{ t('stock.acquisition.debit_credit', accounts(row.kind, row.acquisition_account, row.settlement_account)) }}
          </p>
          <p class="text-xs text-neutral-500">
            {{ t(`stock.acquisition.status_${row.status}`) }}
            <span v-if="row.responsible_name"> · {{ row.responsible_name }}</span>
            <span v-if="row.expected_on"> · {{ t('stock.acquisition.expected') }} {{ formatDate(row.expected_on) }}</span>
          </p>
        </div>
        <p class="tabular-nums">{{ quantityText(row.remaining_quantity) }} · <strong>{{ formatMoney(Number(row.remaining_amount)) }}</strong></p>
        <button type="button" :class="btnOutlineSm('neutral')" :disabled="busy" @click="showCase(Number(row.id))">
          <TabIcon name="eye" /> {{ t('stock.acquisition.detail') }}
        </button>
      </div>
      <p v-if="!data.cases.items.length" class="text-sm text-neutral-500">{{ t('stock.acquisition.no_cases') }}</p>
    </template>
    <template v-if="detail">
      <article ref="detailPanel" tabindex="-1" class="space-y-3 rounded border border-primary-200 p-3">
        <p class="font-semibold">{{ t(`stock.acquisition.${detail.case.kind}`) }} #{{ detail.case.id }} · {{ formatMoney(Number(detail.case.amount)) }}</p>
        <p class="text-sm">
          {{ t('stock.acquisition.debit_credit', accounts(detail.case.kind, detail.case.acquisition_account, detail.case.settlement_account)) }}
        </p>
        <p class="whitespace-pre-wrap break-words text-sm">{{ detail.case.evidence }}</p>
        <div v-if="detail.case.status === 'draft' && canWrite" class="grid gap-2">
          <div v-if="cannotPost" class="space-y-1 text-warning-800">
            <p>{{ t(decisionPeriod?.status === 'closing' && !decisionPeriod.locked
              ? 'stock.acquisition.draft_closing' : 'stock.acquisition.draft_locked') }}</p>
            <RouterLink v-if="decisionPeriod?.status === 'closing' && decisionPeriod.id && auth.canWrite('accounting.periods.close')"
              :to="{ name: 'accounting-period-closing', params: { id: decisionPeriod.id } }" :class="btnOutlineSm('neutral')">
              <TabIcon name="calendar" /> {{ t('stock.acquisition.return_to_closing') }}
            </RouterLink>
          </div>
          <template v-if="proposal?.conflicts.length">
            <p class="text-warning-700">{{ t('stock.acquisition.conflict') }}</p>
            <label class="grid gap-1">
              {{ t('stock.acquisition.adopt') }}
              <select v-model="adoption" class="form-select">
                <option value="">{{ t('stock.acquisition.none') }}</option>
                <option v-for="entry in proposal.conflicts" :key="entry.id" :value="entry.id" :disabled="!entry.adoptable">
                  {{ entry.document_no || entry.id }} · {{ formatDate(entry.entry_date) }} · {{ formatMoney(Number(entry.amount)) }}
                </option>
              </select>
            </label>
          </template>
          <div class="flex flex-wrap gap-2">
            <button type="button" :class="btnFilledSm('success')" :disabled="busy || !proposal || (proposal.conflicts.length > 0 && !adoption) || (cannotPost === true && !adoption)"
              @click="confirmCase">
              <TabIcon name="checkCircle" /> {{ t('stock.acquisition.confirm') }}
            </button>
            <button type="button" :class="btnOutlineSm('danger')" :disabled="busy" @click="pendingReversal = 'case'">
              <TabIcon name="trash" /> {{ t('stock.acquisition.cancel_draft') }}
            </button>
          </div>
        </div>
        <ul v-if="detail.events.length" class="divide-y divide-neutral-100">
          <li v-for="event in detail.events" :key="event.id" class="flex flex-wrap items-center gap-2 py-2 text-sm">
            <span>{{ t(`stock.acquisition.event_${event.kind}`) }} · {{ formatDate(event.document_date) }}</span>
            <span class="tabular-nums">{{ quantityText(event.quantity) }} · {{ formatMoney(Number(event.amount)) }}</span>
            <span v-if="event.journal_entry_id">{{ t('stock.acquisition.entry') }} #{{ event.journal_entry_id }}</span>
            <span v-if="event.reversed_on" class="text-danger-600">{{ t('stock.acquisition.reversed_on') }} {{ formatDate(event.reversed_on) }}</span>
            <button v-else-if="canWrite && (event.kind !== 'opening' || Number(detail.case.released_quantity) === 0)" type="button"
              :class="btnOutlineSm('danger')" :disabled="busy" @click="pendingReversal = Number(event.id)">
              <TabIcon name="cycle" /> {{ t('stock.acquisition.reverse') }}
            </button>
          </li>
        </ul>
        <div v-if="pendingReversal !== null" class="flex flex-wrap items-end gap-2">
          <label class="grid gap-1">
            {{ t('stock.acquisition.reversal_on') }}
            <DateInput v-model="reversalDate" />
          </label>
          <button type="button" :class="btnFilledSm('danger')" :disabled="busy || !reversalDate" @click="cancel">
            <TabIcon name="checkCircle" /> {{ t('stock.acquisition.confirm_reversal') }}
          </button>
          <button type="button" :class="btnOutlineSm('neutral')" @click="pendingReversal = null">
            <TabIcon name="x" /> {{ t('common.cancel') }}
          </button>
        </div>
        <ul v-if="detail.release_candidates.length" class="divide-y divide-neutral-100 border-t border-neutral-200">
          <li v-for="candidate in detail.release_candidates" :key="candidate.key" class="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
            <span>{{ candidate.document_no }} · {{ formatDate(candidate.proof_on) }} · {{ quantityText(candidate.remaining_quantity) }}</span>
            <button v-if="canWrite" type="button" :class="btnOutlineSm('success')" :disabled="busy" @click="release(candidate.key)">
              <TabIcon name="checkCircle" /> {{ t('stock.acquisition.release') }}
            </button>
          </li>
        </ul>
        <p v-if="detail.case.status === 'confirmed' && detail.case.kind === 'transit' && Number(detail.case.released_quantity) < Number(detail.case.quantity)"
          class="text-sm">
          {{ t('stock.acquisition.transit_release_help') }}
        </p>
        <RouterLink v-if="detail.case.status === 'confirmed' && date === detail.case.decision_on && decisionPeriod?.id
          && decisionPeriod.status === 'open' && auth.canWrite('accounting.periods.close')"
          :to="{ name: 'accounting-period-closing', params: { id: decisionPeriod.id } }" :class="btnOutlineSm('neutral')">
          <TabIcon name="calendar" /> {{ t('stock.acquisition.return_to_closing') }}
        </RouterLink>
        <StockAcquisitionReviewPanel v-if="detail.review_context" :key="detail.case.id"
          :record="detail.case" :context="detail.review_context" :reviews="detail.reviews"
          :date="date" :can-write="canWrite" @saved="showCase(detail.case.id)" />
      </article>
    </template>

    <nav v-if="data && (page > 1 || data[view].has_more)" class="flex flex-wrap gap-2" :aria-label="t('stock.acquisition.pages')">
      <button type="button" :class="btnOutlineSm('neutral')" :disabled="busy || page <= 1" @click="page--; load()">
        <TabIcon name="chevronLeft" /> {{ t('common.previous') }}
      </button>
      <button type="button" :class="btnOutlineSm('neutral')" :disabled="busy || !data[view].has_more" @click="page++; load()">
        <TabIcon name="chevronRight" /> {{ t('common.next') }}
      </button>
    </nav>
  </div>
</template>
