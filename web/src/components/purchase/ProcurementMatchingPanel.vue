<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { api } from '@/api/client'
import { apiErrorMessage } from '@/api/errors'
import { formatMoney } from '@/composables/useFormat'
import { useAuthStore } from '@/stores/auth'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'

interface Source {
  id: number
  document_id: number
  kind: 'order' | 'contract'
  number: string
  title: string
  description: string
  unit: string
  mode: 'quantity' | 'amount'
  currency: string
  stock_item_id: number | null
}
interface Part {
  id: number
  line_id: number
  document_id: number
  source: Source | null
  quantity: string | null
  net_amount: string
  gross_amount: string
  ordered_quantity: string | null
  received_quantity: string | null
  previous_quantity: string | null
  remaining_quantity: string | null
  ordered_net: string | null
  previous_net: string
  remaining_net: string | null
  confirmed_at: string | null
  consumed_at: string | null
  issues: string[]
}
interface Line {
  id: number
  description: string
  quantity: string
  unit: string
  net_amount: string
  parts: Part[]
  issues: string[]
  suggestion: { status: 'exact' | 'similar' | 'candidates' | 'missing'; line_ids: number[] } | null
}
interface Review {
  enabled: true
  editable: boolean
  currency: string
  version: string
  lines: Line[]
  choices: Source[]
  issues: string[]
  references: Partial<Record<Source['kind'], string>>
  requesters: { id: number; name: string }[]
  short_eligible: boolean
}
interface DraftPart {
  key: number
  invoice_item_id: number
  line_id: number | null
  net_amount: string
  quantity: string
  received: boolean
}

const props = defineProps<{ invoiceId: number; refreshKey: number; locked?: boolean }>()
const emit = defineEmits<{ saved: [] }>()
const auth = useAuthStore()
const { t, n } = useI18n()
const review = ref<Review | null>(null)
const search = ref('')
const error = ref('')
const saving = ref(false)
const searching = ref(false)
const draft = ref<DraftPart[] | null>(null)
const references = ref({ order: '', contract: '' })
const allowed = computed(() => review.value?.editable && auth.canWrite('purchase_invoices') && !props.locked)
const selection = computed(() => new Map(review.value?.choices.map(source => [source.id, source])))
const field = 'rounded border border-neutral-300 bg-surface px-2 py-1.5 text-sm'
let request = 0
let nextKey = 0

function path() { return `/procurement/invoices/${props.invoiceId}` }

async function load(filter = '') {
  const id = ++request
  error.value = ''
  searching.value = true
  try {
    const result = (await api.get<Review | { enabled: false }>(path(), { params: { q: filter } })).data
    if (id !== request) return
    if (draft.value && review.value && result.enabled) {
      const entries = new Map([...review.value.choices, ...result.choices].map(source => [source.id, source]))
      const chosen = draft.value.flatMap(part => part.line_id !== null ? [part.line_id] : [])
      const extra = chosen.map(line => entries.get(line)).filter((source): source is Source => !!source)
      review.value = { ...review.value, choices: [...new Map([...result.choices, ...extra].map(source => [source.id, source])).values()] }
    } else {
      review.value = result.enabled ? result : null
    }
  } catch (e) {
    if (id === request) error.value = apiErrorMessage(e)
  } finally {
    if (id === request) searching.value = false
  }
}

function begin() {
  references.value = { order: review.value?.references.order ?? '', contract: review.value?.references.contract ?? '' }
  draft.value = review.value?.lines.flatMap(line => line.parts.map(part => ({
    key: nextKey++, invoice_item_id: line.id, line_id: part.line_id, net_amount: part.net_amount,
    quantity: part.quantity ?? '', received: part.confirmed_at !== null,
  }))) ?? []
}

function add(line: Line, sourceId: number | null = null) {
  if (!draft.value) begin()
  const first = draft.value?.some(part => part.invoice_item_id === line.id) === false
  const source = sourceId === null ? null : selection.value.get(sourceId)
  draft.value?.push({
    key: nextKey++, invoice_item_id: line.id, line_id: sourceId, net_amount: first ? line.net_amount : '',
    quantity: first && source?.mode === 'quantity' ? line.quantity : '', received: false,
  })
}

const suggestions = computed(() => review.value?.lines.filter(line =>
  !line.parts.length && line.suggestion?.status === 'exact' && line.suggestion.line_ids.length === 1
  && selection.value.has(line.suggestion.line_ids[0]!)) ?? [])

function useSuggestions() {
  if (draft.value || !allowed.value) return
  for (const line of suggestions.value) add(line, line.suggestion!.line_ids[0]!)
}

function changeSource(part: DraftPart, line: Line) {
  const source = part.line_id === null ? null : selection.value.get(part.line_id)
  part.received = false
  part.quantity = source?.mode === 'quantity' && draft.value?.filter(row => row.invoice_item_id === line.id).length === 1 ? line.quantity : ''
}

function remove(key: number) {
  if (draft.value) draft.value = draft.value.filter(row => row.key !== key)
}

function cancel() {
  draft.value = null
  search.value = ''
  void load()
}

async function save() {
  if (!allowed.value || !review.value || !draft.value) return
  const invoice = props.invoiceId
  const payload = {
    version: review.value.version,
    references: references.value,
    allocations: draft.value.map(({ invoice_item_id, line_id, net_amount, quantity, received }) => ({
      invoice_item_id, line_id, net_amount, quantity: quantity || null, received,
    })),
  }
  saving.value = true
  error.value = ''
  try {
    const { data } = await api.put<Review>(path(), payload)
    if (invoice !== props.invoiceId) return
    review.value = data
    draft.value = null
    search.value = ''
    emit('saved')
  } catch (e) {
    if (invoice === props.invoiceId) error.value = apiErrorMessage(e)
  } finally {
    saving.value = false
  }
}

function sourceLabel(source: Source) {
  return [source.number, source.description].join(' · ')
}

function money(amount: string | null, currency: string) {
  return amount === null ? '–' : formatMoney(Number(amount), currency)
}

function quantity(value: string) {
  return n(Number(value), { maximumFractionDigits: 4 })
}

function isCandidate(line: Line, sourceId: number) {
  return line.suggestion?.line_ids.includes(sourceId) === true
}

watch(() => [props.invoiceId, props.refreshKey], () => {
  draft.value = null
  search.value = ''
  void load()
}, { immediate: true })
</script>

<template>
  <section v-if="review" class="rounded-lg border border-neutral-200 bg-surface p-4 space-y-3" data-test="procurement-matching">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h3 class="font-semibold">{{ t('procurement_match.title') }}</h3>
      <button v-if="allowed && !draft && suggestions.length > 1" type="button" :class="btnOutlineSm('primary')" @click="useSuggestions">
        {{ t('procurement_match.use_all', { count: suggestions.length }) }}
      </button>
      <button v-if="allowed && !draft && review.lines.length" type="button" :class="btnOutlineSm('primary')" @click="begin">
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
        {{ t('procurement_match.edit') }}
      </button>
    </div>
    <p v-if="error" role="alert" class="text-sm text-danger-600">{{ error }}</p>
    <div v-if="!draft" class="text-sm">
      <p v-if="review.short_eligible" class="text-success-700">{{ t('procurement_match.requesters', { names: review.requesters.map(person => person.name).join(', ') }) }}</p>
      <p v-else class="text-warning-700">{{ t('procurement_match.full_path') }}</p>
      <ul v-if="review.issues.length" class="list-disc ps-5 text-neutral-700">
        <li v-for="issue in review.issues" :key="issue">{{ t(`procurement_match.issue.${issue}`) }}</li>
      </ul>
    </div>
    <p v-if="review.references.order || review.references.contract" class="flex flex-wrap gap-3 text-sm text-neutral-600">
      <span v-if="review.references.order">{{ t('procurement_match.order_ref', { reference: review.references.order }) }}</span>
      <span v-if="review.references.contract">{{ t('procurement_match.contract_ref', { reference: review.references.contract }) }}</span>
    </p>
    <div v-if="draft" class="flex flex-wrap items-end gap-2">
      <label class="text-sm">{{ t('procurement_match.search_label') }}
        <input v-model="search" :class="[field, 'mt-1 block w-full']" maxlength="120" type="search" @keydown.enter.prevent="load(search)" />
      </label>
      <button type="button" :class="btnOutlineSm()" :disabled="searching || saving" @click="load(search)">
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.search" /></svg>
        {{ t('procurement_match.search') }}
      </button>
    </div>
    <div v-if="draft" class="flex flex-wrap gap-2">
      <label class="text-sm">{{ t('procurement_match.order_number') }}
        <input v-model="references.order" maxlength="120" :class="[field, 'mt-1 block w-full']" />
      </label>
      <label class="text-sm">{{ t('procurement_match.contract_number') }}
        <input v-model="references.contract" maxlength="120" :class="[field, 'mt-1 block w-full']" />
      </label>
    </div>
    <p v-if="draft && !review.choices.length && !searching" class="text-sm text-neutral-600">{{ t('procurement_match.no_sources') }}</p>
    <form class="space-y-2" @submit.prevent="save">
      <fieldset :disabled="saving || !allowed" class="divide-y divide-neutral-200">
        <section v-for="line in review.lines" :key="line.id" class="space-y-2 py-2 text-sm">
          <h4 class="font-medium">{{ line.description }} · {{ quantity(line.quantity) }} {{ line.unit }} · {{ money(line.net_amount, review.currency) }}</h4>
          <div v-if="line.suggestion && (!line.parts.length || draft)" class="flex flex-wrap items-center gap-2 text-neutral-700">
            <span>{{ t(`procurement_match.suggestion.${line.suggestion.status}`) }}</span>
            <span v-for="sourceId in line.suggestion.line_ids.slice(0, 3)" :key="sourceId" class="font-medium">
              {{ selection.get(sourceId)?.number }}
            </span>
            <button v-if="allowed && line.suggestion.status === 'exact' && line.suggestion.line_ids[0] && selection.has(line.suggestion.line_ids[0]) && !draft?.some(part => part.invoice_item_id === line.id) && !line.parts.length"
              type="button" :class="btnOutlineSm('primary')" @click="add(line, line.suggestion.line_ids[0])">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
              {{ t('procurement_match.use_suggestion') }}
            </button>
          </div>
          <template v-if="draft">
            <div v-for="part in draft.filter(row => row.invoice_item_id === line.id)" :key="part.key" class="flex flex-wrap items-end gap-2 rounded-md bg-neutral-50 p-2">
              <label class="min-w-0 grow">{{ t('procurement_match.source') }}
                <select v-model="part.line_id" :class="[field, 'mt-1 block w-full']" required @change="changeSource(part, line)">
                  <option :value="null" disabled>{{ t('procurement_match.pick_source') }}</option>
                  <option v-if="part.line_id !== null && !selection.has(part.line_id)" :value="part.line_id">{{ t('procurement_match.issue.source_missing') }}</option>
                  <option v-for="source in review.choices" :key="source.id" :value="source.id"
                    :disabled="draft.some(row => row.invoice_item_id === line.id && row.key !== part.key && row.line_id === source.id)">
                    {{ isCandidate(line, source.id) ? t('procurement_match.suggested_source', { source: sourceLabel(source) }) : sourceLabel(source) }}
                  </option>
                </select>
              </label>
              <label>{{ t('procurement_match.net') }}
                <input v-model="part.net_amount" :class="[field, 'mt-1 block w-28']" inputmode="decimal" type="text" pattern="[0-9]+([.,][0-9]{1,2})?" required
                  @change="part.net_amount = part.net_amount.replace(',', '.'); part.received = false" />
              </label>
              <label v-if="part.line_id !== null">{{ t('procurement_match.quantity') }}
                <input v-model="part.quantity" :class="[field, 'mt-1 block w-24']" inputmode="decimal" type="text" pattern="[0-9]+([.,][0-9]{1,4})?"
                  :required="selection.get(part.line_id)?.mode === 'quantity'" @change="part.quantity = part.quantity.replace(',', '.'); part.received = false" />
              </label>
              <label v-if="part.line_id !== null && selection.get(part.line_id)?.stock_item_id === null" class="flex items-center gap-1 self-center">
                <input v-model="part.received" type="checkbox" /> {{ t('procurement_match.confirm_service') }}
              </label>
              <button type="button" :class="btnOutlineSm('danger')" @click="remove(part.key)">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
                {{ t('procurement_match.remove') }}
              </button>
            </div>
            <button v-if="review.choices.length && Number(line.net_amount) > 0" type="button" :class="btnOutlineSm()" @click="add(line)">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
              {{ t('procurement_match.add_part') }}
            </button>
          </template>
          <template v-else>
            <div v-for="part in line.parts" :key="part.id" class="space-y-1 rounded-md bg-neutral-50 p-2">
              <RouterLink class="font-medium text-primary-700 hover:underline" :to="`/purchase/procurement/${part.document_id}`">{{ part.source ? sourceLabel(part.source) : `#${part.document_id}` }}</RouterLink>
              <div class="flex flex-wrap gap-x-3 gap-y-1">
                <span v-if="part.source">{{ t('procurement_match.ordered', { amount: money(part.ordered_net, part.source.currency) }) }}<template v-if="part.ordered_quantity !== null"> · {{ quantity(part.ordered_quantity) }} {{ part.source.unit }}</template></span>
                <span v-if="part.received_quantity !== null">{{ t('procurement_match.received', { quantity: quantity(part.received_quantity), unit: part.source?.unit ?? line.unit }) }}</span>
                <span v-if="part.confirmed_at">{{ t('procurement_match.service_received') }}</span>
                <span>{{ t('procurement_match.previous', { amount: money(part.previous_net, part.source?.currency ?? review.currency) }) }}<template v-if="part.previous_quantity !== null"> · {{ quantity(part.previous_quantity) }} {{ part.source?.unit }}</template></span>
                <span>{{ t('procurement_match.requested', { amount: money(part.net_amount, review.currency) }) }}<template v-if="part.quantity !== null"> · {{ quantity(part.quantity) }} {{ line.unit }}</template></span>
                <span v-if="part.source">{{ t('procurement_match.remaining', { amount: money(part.remaining_net, part.source.currency) }) }}<template v-if="part.remaining_quantity !== null"> · {{ quantity(part.remaining_quantity) }} {{ part.source.unit }}</template></span>
              </div>
              <ul v-if="part.issues.length" class="list-disc ps-5 text-warning-700">
                <li v-for="issue in part.issues" :key="issue">{{ t(`procurement_match.issue.${issue}`) }}</li>
              </ul>
            </div>
            <p v-if="line.issues.length" class="text-warning-700">{{ line.issues.map(issue => t(`procurement_match.issue.${issue}`)).join(' ') }}</p>
          </template>
        </section>
      </fieldset>
      <div v-if="draft" class="flex flex-wrap gap-2">
        <button type="submit" :class="btnOutlineSm('primary')" :disabled="saving || !allowed">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ t('procurement_match.save') }}
        </button>
        <button type="button" :class="btnOutlineSm()" :disabled="saving" @click="cancel">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
      </div>
    </form>
  </section>
</template>
