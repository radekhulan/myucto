<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import { purchaseInvoicesApi } from '@/api/purchaseInvoices'
import {
  purchaseApprovalWorkflowApi,
  type ApprovalSimulationResult,
  type ApprovalSimulationSource,
  type PurchaseApprovalWorkflowInput,
  type PurchaseApprovalWorkflowSettings,
} from '@/api/purchaseApprovalWorkflow'
import PurchaseApprovalWorkflowPreview from '@/components/purchase/PurchaseApprovalWorkflowPreview.vue'
import VendorPicker from '@/components/purchase/VendorPicker.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { formatMoney } from '@/composables/useFormat'
import { ICONS, btnFilled, btnOutlineSm } from '@/components/ui/buttonStyles'

const props = defineProps<{
  settings: PurchaseApprovalWorkflowSettings
  configuration: PurchaseApprovalWorkflowInput
  validate: () => boolean
  canReadInvoices: boolean
}>()
const { t } = useI18n()
const sources = ['model', 'invoice', 'sample'] as const
const source = ref<typeof sources[number]>('model')
const kind = ref(props.settings.document_kinds[0] ?? 'invoice')
const amount = ref<number | ''>(0)
const currency = ref('CZK')
const rate = ref<number | ''>('')
const vendor = ref<number | null>(null)
const submitter = ref<number | null>(null)
const divisions = ref<{ value_id: number; amount: number | '' }[]>([])
const sampleSize = ref(10)
const invoiceId = ref<number | null>(null)
const invoiceOptions = ref<{ value: number; label: string; secondary: string }[]>([])
const selectedInvoice = ref<typeof invoiceOptions.value[number] | null>(null)
const invoiceLoading = ref(false)
const invoiceError = ref('')
const error = ref('')
const result = ref<ApprovalSimulationResult | null>(null)
const loading = ref(false)
const labelClass = 'grid min-w-0 content-start gap-1 text-sm font-medium text-neutral-700'
const fieldClass = 'w-full min-w-0 h-9 rounded-md border border-neutral-300 bg-surface px-2 text-sm'
let searchVersion = 0
let simulationVersion = 0

const payload = computed<ApprovalSimulationSource | null>(() => {
  if (source.value === 'sample') return Number.isInteger(sampleSize.value) && sampleSize.value >= 1 && sampleSize.value <= 30
    ? { sample_size: sampleSize.value }
    : null
  if (source.value === 'invoice') return invoiceId.value ? { invoice_id: invoiceId.value } : null
  const currencyCode = currency.value.toUpperCase()
  if (!Number.isFinite(amount.value) || !/^[A-Z]{3}$/.test(currencyCode)
    || (rate.value !== '' && (!Number.isFinite(rate.value) || rate.value <= 0))
    || divisions.value.some(item => !item.value_id || !Number.isFinite(item.amount))) return null
  return {
    model: {
      document_kind: kind.value, total_without_vat: Number(amount.value), currency: currencyCode,
      exchange_rate: rate.value === '' || currencyCode === 'CZK' ? undefined : rate.value,
      vendor_id: vendor.value ?? undefined, submitted_by: submitter.value ?? undefined,
      dimensions: divisions.value.map(item => ({ value_id: item.value_id, amount: Number(item.amount) })),
    },
  }
})

watch(() => JSON.stringify([props.configuration, payload.value]), () => {
  simulationVersion++
  result.value = null
  error.value = ''
  loading.value = false
})

async function searchInvoices(q: string) {
  const request = ++searchVersion
  invoiceLoading.value = true
  invoiceError.value = ''
  try {
    const response = await purchaseInvoicesApi.listGrouped({ q, status: 'draft', per_page: 30, group_by_month: false })
    if (request !== searchVersion) return
    invoiceOptions.value = response.data.flatMap(group => group.invoices).map(invoice => ({
      value: invoice.id,
      label: invoice.vendor_invoice_number || `#${invoice.id}`,
      secondary: invoice.vendor_company_name ?? '',
    }))
  } catch (e) {
    if (request === searchVersion) invoiceError.value = apiErrorMessage(e)
  } finally {
    if (request === searchVersion) invoiceLoading.value = false
  }
}

function selectInvoice(id: number | null) {
  invoiceId.value = id
  selectedInvoice.value = invoiceOptions.value.find(option => option.value === id) ?? null
}

async function simulate() {
  if (!props.validate() || loading.value) return
  const input = payload.value
  if (!input) {
    error.value = t('flow_setup.sim_invalid')
    return
  }
  const request = ++simulationVersion
  result.value = null
  loading.value = true
  error.value = ''
  try {
    const response = await purchaseApprovalWorkflowApi.simulate(props.configuration, input)
    if (request === simulationVersion) result.value = response
  } catch (e) {
    if (request === simulationVersion) error.value = apiErrorMessage(e)
  } finally {
    if (request === simulationVersion) loading.value = false
  }
}

function ruleName(id: number): string {
  return props.settings.rules.find(rule => rule.id === id)?.name || `#${id}`
}

function dimensionName(id: number | null): string {
  if (id === null) return t('purchase_approval.workflow.whole_invoice')
  return props.settings.dimension_values.find(dimension => dimension.id === id)?.name ?? `#${id}`
}
</script>

<template>
  <div class="space-y-4 rounded-lg border border-neutral-200 bg-surface p-5">
    <p class="text-sm text-neutral-600">{{ t('flow_setup.sim_intro') }}</p>
    <label :class="[labelClass, 'max-w-sm']">
      {{ t('flow_setup.sim_source') }}
      <select v-model="source" :class="fieldClass">
        <option v-for="name in sources.filter(name => name === 'model' || canReadInvoices)" :key="name" :value="name">{{ t(`flow_setup.source_${name}`) }}</option>
      </select>
    </label>
    <template v-if="source === 'model'">
      <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <label :class="labelClass">
          {{ t('purchase_invoice.fields.document_kind') }}
          <select v-model="kind" :class="fieldClass">
            <option v-for="item in settings.document_kinds" :key="item" :value="item">
              {{ t(item === 'order' || item === 'contract' ? `procurement.kind.${item}` : `purchase_invoice.document_kind.${item}`) }}
            </option>
          </select>
        </label>
        <label :class="labelClass">
          {{ t('flow_setup.net_amount') }}
          <input v-model.number="amount" :class="fieldClass" type="number" step="0.01" />
        </label>
        <label :class="labelClass">
          {{ t('flow_setup.currency') }}
          <input v-model.trim="currency" :class="fieldClass" maxlength="3" type="text" class="uppercase" />
        </label>
        <label v-if="currency.toUpperCase() !== 'CZK'" :class="labelClass">
          {{ t('flow_setup.exchange_rate') }}
          <input v-model.number="rate" :class="fieldClass" type="number" step="any" min="0" />
        </label>
        <VendorPicker v-model="vendor" />
        <label :class="labelClass">
          {{ t('flow_setup.submitter') }}
          <select v-model="submitter" :class="fieldClass">
            <option :value="null">{{ t('flow_setup.submitter_unknown') }}</option>
            <option v-for="user in settings.users" :key="user.id" :value="user.id">{{ user.name }}</option>
          </select>
        </label>
      </div>
      <div v-if="settings.dimension_values.length" class="space-y-2 border-t border-neutral-200 pt-3">
        <h3 class="text-sm font-semibold">{{ t('flow_setup.allocations') }}</h3>
        <p class="text-sm text-neutral-600">{{ t('flow_setup.allocations_hint') }}</p>
        <div v-for="(division, index) in divisions" :key="index" class="grid items-end gap-2 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_auto]">
          <label :class="labelClass">
            {{ t('purchase_approval.workflow.scope') }}
            <select v-model="division.value_id" :class="fieldClass">
              <option :value="0" disabled>{{ t('purchase_approval.workflow.choose') }}</option>
              <option v-for="item in settings.dimension_values" :key="item.id" :value="item.id"
                :disabled="divisions.some((other, otherIndex) => index !== otherIndex && other.value_id === item.id)">
                {{ item.type_name }} · {{ item.code }} {{ item.name }}
              </option>
            </select>
          </label>
          <label :class="labelClass">
            {{ t('flow_setup.net_amount') }}
            <input v-model.number="division.amount" :class="fieldClass" type="number" step="0.01" />
          </label>
          <button type="button" :class="[btnOutlineSm('danger'), 'justify-self-start']" @click="divisions.splice(index, 1)">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
            {{ t('flow_setup.remove_allocation') }}
          </button>
        </div>
        <button type="button" :class="btnOutlineSm('primary')" :disabled="divisions.length >= Math.min(100, settings.dimension_values.length)"
          @click="divisions.push({ value_id: 0, amount: 0 })">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
          {{ t('flow_setup.add_allocation') }}
        </button>
      </div>
    </template>
    <div v-else-if="source === 'invoice'" class="max-w-lg space-y-1">
      <SearchableSelect :model-value="invoiceId" :selected-option="selectedInvoice" :options="invoiceOptions" :loading="invoiceLoading"
        remote :aria-label="t('flow_setup.search_invoice')" :placeholder="t('flow_setup.search_invoice')"
        @search="searchInvoices" @update:model-value="selectInvoice" />
      <p v-if="invoiceError" role="alert" class="text-sm text-danger-700">{{ invoiceError }}</p>
    </div>
    <div v-else class="space-y-2">
      <label :class="[labelClass, 'max-w-xs']">
        {{ t('flow_setup.sample_size') }}
        <input v-model.number="sampleSize" :class="fieldClass" type="number" min="1" max="30" />
      </label>
      <p class="text-sm text-neutral-600">{{ t('flow_setup.sample_hint') }}</p>
    </div>
    <button type="button" :class="btnFilled('primary')" :disabled="loading" @click="simulate">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.eye" /></svg>
      {{ loading ? t('common.loading') : t('flow_setup.simulate') }}
    </button>
    <p v-if="error" role="alert" class="rounded-md border border-danger-300 bg-danger-50 p-3 text-sm text-danger-700">{{ error }}</p>
    <section v-if="result" class="space-y-3 border-t border-neutral-200 pt-4" aria-live="polite">
      <h3 class="font-semibold">{{ t('flow_setup.sim_results') }}</h3>
      <p v-if="!result.results.length" class="text-sm text-neutral-500">{{ t('flow_setup.sim_empty') }}</p>
      <template v-if="result.analysis && result.results.length">
        <div class="flex flex-wrap gap-2 text-sm">
          <span class="rounded-md bg-neutral-100 px-2 py-1">{{ t('flow_setup.fallback_count', { n: result.analysis.fallback_count }) }}</span>
          <span class="rounded-md px-2 py-1" :class="result.analysis.blocked_count ? 'bg-warning-50 text-warning-800' : 'bg-neutral-100'">
            {{ t('flow_setup.blocked_count', { n: result.analysis.blocked_count }) }}
          </span>
        </div>
        <details v-if="result.analysis.rules.length" class="rounded-md border border-neutral-200 p-3 text-sm">
          <summary class="cursor-pointer font-medium">{{ t('flow_setup.rule_hits') }}</summary>
          <ul class="mt-2 space-y-1">
            <li v-for="hit in result.analysis.rules" :key="hit.id">
              {{ t('flow_setup.rule_hit', { rule: ruleName(hit.id), matched: hit.matched, applied: hit.applied }) }}
            </li>
          </ul>
        </details>
        <ul v-if="result.analysis.overlaps.length" class="space-y-1 rounded-md border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">
          <li v-for="item in result.analysis.overlaps" :key="`${item.selected_rule_id}-${item.shadowed_rule_id}`">
            {{ t('flow_setup.overlap', { rule: ruleName(item.shadowed_rule_id), first: ruleName(item.selected_rule_id), n: item.count }) }}
          </li>
        </ul>
        <details v-if="result.analysis.work.length" class="rounded-md border border-neutral-200 p-3 text-sm">
          <summary class="cursor-pointer font-medium">{{ t('flow_setup.workload') }}</summary>
          <ul class="mt-2 space-y-1">
            <li v-for="person in result.analysis.work" :key="person.user_id">
              {{ t('flow_setup.workload_change', person) }}
            </li>
          </ul>
        </details>
      </template>
      <details v-for="(item, index) in result.results" :key="item.invoice_id ?? index" :open="result.results.length === 1"
        class="rounded-md border border-neutral-200 p-3">
        <summary class="cursor-pointer text-sm font-semibold">
          {{ item.label || (item.invoice_id ? t('flow_setup.invoice_label', { id: item.invoice_id }) : t('flow_setup.source_model')) }}
        </summary>
        <div class="mt-3 grid gap-3 lg:grid-cols-2">
          <section class="min-w-0 space-y-2">
            <h4 class="text-sm font-semibold">{{ t('flow_setup.current_plan') }}</h4>
            <PurchaseApprovalWorkflowPreview v-if="item.current?.groups.length || item.current?.errors.length" :plan="item.current" />
            <ul v-else-if="item.legacy_required?.length" class="space-y-1 rounded-md border border-neutral-200 p-3 text-sm text-neutral-700">
              <li v-for="legacy in item.legacy_required" :key="legacy.dimension_value_id">
                {{ legacy.dimension_name }} · {{ legacy.name || t('flow_setup.owner_unassigned') }}
                <span v-if="legacy.amount_czk != null"> · {{ formatMoney(legacy.amount_czk, 'CZK') }}</span>
              </li>
            </ul>
            <p v-else class="text-sm text-neutral-500">{{ t('flow_setup.no_plan') }}</p>
          </section>
          <section class="min-w-0 space-y-2">
            <h4 class="text-sm font-semibold">{{ t('flow_setup.proposed_plan') }}</h4>
            <p v-if="item.proposed?.fallback_used" class="text-sm text-neutral-600">{{ t('flow_setup.fallback_used') }}</p>
            <p v-if="item.proposed?.amount_czk != null" class="text-sm text-neutral-600">
              {{ t('flow_setup.amt_used', { amount: formatMoney(item.proposed.amount_czk, 'CZK') }) }}
            </p>
            <p v-if="item.proposed?.credit_note_amount === 'absolute'" class="text-sm text-neutral-600">{{ t('flow_setup.absolute_used') }}</p>
            <p v-if="item.proposed?.rate != null" class="text-sm text-neutral-600">{{ t('flow_setup.rate_used', { rate: item.proposed.rate }) }}</p>
            <PurchaseApprovalWorkflowPreview v-if="item.proposed?.groups.length || item.proposed?.errors.length" :plan="item.proposed" />
            <p v-else class="text-sm text-neutral-500">{{ t('flow_setup.no_plan') }}</p>
            <ul v-if="item.proposed?.matches?.length" class="space-y-1 text-sm text-neutral-600">
              <li v-for="(match, matchIndex) in item.proposed.matches" :key="matchIndex">
                {{ t('flow_setup.scope_matches', {
                  scope: dimensionName(match.dimension_value_id),
                  rule: match.selected_rule_id == null ? t('flow_setup.no_match') : ruleName(match.selected_rule_id),
                  matches: [...new Set([...match.matching_rule_ids, ...match.additional_rule_ids])].map(ruleName).join(', ') || t('flow_setup.no_match'),
                }) }}
              </li>
            </ul>
          </section>
        </div>
      </details>
    </section>
  </div>
</template>
