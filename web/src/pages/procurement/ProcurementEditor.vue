<script setup lang="ts">
import { computed, onActivated, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import {
  procurementApi, type ProcurementDocument, type ProcurementDocumentInput, type ProcurementLineInput, type ProcurementLookups,
} from '@/api/procurement'
import ProcurementDimensionPicker from '@/components/procurement/ProcurementDimensionPicker.vue'
import ProcurementLineEditor from '@/components/procurement/ProcurementLineEditor.vue'
import VendorPicker from '@/components/purchase/VendorPicker.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { useDemoMode } from '@/composables/useDemoMode'
import { useToast } from '@/composables/useToast'
import { useUnsavedGuard } from '@/composables/useUnsavedGuard'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { appIsoDate } from '@/utils/date'
import { contractTypes, emptyLine, fieldClass, labelClass, paymentDates, procurementBack, procurementDetail, secureAttachment } from './procurementModel'

const route = useRoute()
const router = useRouter()
const supplier = useSupplierStore()
const auth = useAuthStore()
const { t } = useI18n()
const toast = useToast()
const { blockDemoMutation } = useDemoMode()
const id = computed(() => Number(route.params.id) || undefined)
const document = ref<ProcurementDocument | null>(null)
const lookups = ref<ProcurementLookups | null>(null)
const model = ref<ProcurementDocumentInput | null>(null)
const defaultDimensions = ref<number[]>([])
const lineKeys = ref<number[]>([])
const loading = ref(true)
const saving = ref(false)
const failed = ref('')
const error = ref('')
const disabled = ref(false)
const firstPayment = ref('')
const periods = ref(12)
const frequency = ref(1)
let generation = 0
let nextLineKey = 0

const snapshot = () => model.value
const unsaved = useUnsavedGuard({ state: snapshot, ready: () => !loading.value && model.value !== null })
const stock = computed(() => !!document.value?.purchase_order_id)
const currencyCode = computed(() => lookups.value?.currencies.find(row => row.id === model.value?.currency_id)?.code ?? 'CZK')
const availableContracts = computed(() => lookups.value?.contracts?.filter(item =>
  item.id !== document.value?.id && item.vendor_id === model.value?.vendor_id && item.currency_id === model.value?.currency_id) ?? [])
const availableFrameworks = computed(() => lookups.value?.frameworks.filter(item =>
  item.vendor_id === model.value?.vendor_id && item.currency_id === model.value?.currency_id) ?? [])
const dates = computed(() => paymentDates(firstPayment.value, periods.value, frequency.value))

function loadModel(current: ProcurementDocument | null, options: ProcurementLookups) {
  defaultDimensions.value = []
  firstPayment.value = ''
  periods.value = 12
  frequency.value = 1
  const kind = current?.kind ?? (route.query.tab === 'contracts' ? 'contract' : 'order')
  const requester = current?.requester_id ?? options.users.find(user => user.id === auth.user?.id)?.id ?? null
  const lines = current?.lines.map(line => ({
    description: line.description, unit: line.unit ?? '', quantity: line.quantity, unit_price: line.unit_price,
    vat_rate: line.vat_rate, requester_id: line.requester_id, dimension_ids: [...(line.dimension_ids ?? [])],
    due_date: line.due_date, delivery_date: line.delivery_date, mode: line.mode,
    purchase_order_line_id: line.purchase_order_line_id,
  })) ?? [emptyLine(null, [])]
  model.value = {
    kind, requester_id: requester, lines, number: current?.number ?? '', title: current?.title ?? '',
    vendor_id: current?.vendor_id ?? null,
    buyer_id: current?.buyer_id ?? options.users.find(user => user.id === auth.user?.id)?.id ?? null,
    currency_id: current?.currency_id ?? options.currencies.find(item => item.code === 'CZK')?.id ?? null,
    exchange_rate: current?.exchange_rate ?? 1, document_date: current?.document_date ?? appIsoDate(),
    valid_until: current?.valid_until ?? null, note: current?.note ?? '',
    attachment_url: current?.attachment_url ?? null,
    parent_id: current?.parent_id ?? null, contract_type: current?.contract_type ?? (kind === 'contract' ? 'fixed' : null),
    revision: current?.revision,
  }
  lineKeys.value = lines.map(() => ++nextLineKey)
  unsaved.markSaved()
}

async function load() {
  const request = ++generation
  loading.value = true
  saving.value = false
  failed.value = ''
  error.value = ''
  disabled.value = false
  model.value = null
  document.value = null
  lookups.value = null
  try {
    const settings = await procurementApi.settings()
    if (request !== generation) return
    if (!settings.enabled || (!id.value && route.query.tab === 'contracts' && !settings.contracts_enabled)) {
      disabled.value = true
      return
    }
    const [current, options] = await Promise.all([id.value ? procurementApi.document(id.value) : null, procurementApi.lookups()])
    if (request !== generation) return
    document.value = current
    lookups.value = options
    if (!options.can_write || (current && !(current.can_edit ?? ['draft', 'rejected'].includes(current.status)))) {
      failed.value = t('procurement.editor.read_only')
      return
    }
    loadModel(current, options)
  } catch (reason) {
    if (request === generation) failed.value = apiErrorMessage(reason, t('errors.generic'))
  } finally {
    if (request === generation) loading.value = false
  }
}

function addLine() {
  if (!model.value) return
  model.value.lines.push(emptyLine(null, defaultDimensions.value))
  lineKeys.value.push(++nextLineKey)
}

function removeLine(index: number) {
  model.value?.lines.splice(index, 1)
  lineKeys.value.splice(index, 1)
}

function updateCurrency() {
  if (!model.value) return
  model.value.parent_id = null
  model.value.exchange_rate = currencyCode.value === 'CZK' ? 1 : ''
}

function addPayments() {
  const first = model.value?.lines[0]
  if (!model.value || !first || !dates.value.length) return
  const parts: ProcurementLineInput[] = dates.value.map(due_date => ({
    ...first, due_date, dimension_ids: [...first.dimension_ids],
  }))
  const addedKeys = parts.map(() => ++nextLineKey)
  model.value.lines.splice(0, 1, ...parts)
  lineKeys.value.splice(0, 1, ...addedKeys)
  firstPayment.value = ''
}

async function save() {
  const draft = model.value
  if (!draft || saving.value || blockDemoMutation()) return
  error.value = ''
  if (!draft.vendor_id) {
    error.value = t('procurement.editor.vendor_required')
    return
  }
  if (draft.attachment_url && !secureAttachment(draft.attachment_url)) {
    error.value = t('procurement.editor.attachment_https')
    return
  }
  const payload: ProcurementDocumentInput = {
    ...draft, buyer_id: draft.buyer_id ?? auth.user?.id ?? null,
    valid_until: draft.valid_until || null, attachment_url: secureAttachment(draft.attachment_url) ?? null,
    exchange_rate: String(draft.exchange_rate).replace(',', '.'),
    lines: draft.lines.map(line => ({
      ...line, quantity: line.mode === 'amount' ? 1 : line.quantity,
      unit_price: typeof line.unit_price === 'number' ? line.unit_price.toFixed(6) : line.unit_price,
      due_date: line.due_date || null, delivery_date: line.delivery_date || null,
      requester_id: line.requester_id ?? draft.requester_id,
    })),
  }
  const request = generation
  saving.value = true
  try {
    const saved = await procurementApi.saveDocument(payload, id.value)
    if (request !== generation) return
    unsaved.allowLeave()
    toast.success(t('procurement.editor.saved'))
    await router.replace(procurementDetail(saved.id))
  } catch (reason) {
    if (request !== generation) return
    error.value = apiErrorCode(reason) === 'stale_document'
      ? t('procurement.editor.stale')
      : apiErrorMessage(reason, t('errors.generic'))
  } finally {
    if (request === generation) saving.value = false
  }
}

watch([id, () => supplier.currentSupplierId, () => id.value ? null : route.query.tab], load, { immediate: true })
onActivated(() => {
  if (!loading.value && !saving.value && !unsaved.isDirty()) void load()
})
</script>

<template>
  <div class="space-y-4">
    <RouterLink :to="document ? procurementDetail(document.id) : procurementBack(model?.kind)"
      :class="btnOutline('neutral')">
      <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
      {{ t('procurement.back') }}
    </RouterLink>
    <p v-if="loading" role="status" class="py-8 text-center text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <EmptyState v-else-if="disabled" boxed icon="lock" :title="t('procurement.disabled')" />
    <EmptyState v-else-if="failed" variant="failed" boxed :message="failed" @action="load" />
    <form v-else-if="model && lookups" class="space-y-4" @submit.prevent="save">
      <h1 class="text-2xl font-semibold">{{ t(`procurement.editor.${id ? 'edit' : 'new'}_${model.kind}`) }}</h1>
      <p v-if="stock" class="rounded-md border border-primary-200 bg-primary-50 p-3 text-sm text-primary-800">{{ t('procurement.editor.stock_hint') }}</p>
      <fieldset :disabled="saving" class="grid min-w-0 gap-4 rounded-lg border border-neutral-200 bg-surface p-4 sm:grid-cols-2 lg:grid-cols-3">
        <label :class="[labelClass, 'lg:col-span-2']">
          {{ t('procurement.fields.title') }}
          <input v-model.trim="model.title" required maxlength="240" :class="fieldClass" />
        </label>
        <label :class="labelClass">
          {{ t('procurement.fields.number') }}
          <input v-model.trim="model.number" maxlength="80" :readonly="stock" :placeholder="t('procurement.editor.auto_number')" :class="fieldClass" />
        </label>
        <VendorPicker v-if="!stock" v-model="model.vendor_id" @update:model-value="model.parent_id = null" />
        <div v-else class="grid content-start gap-1 text-sm">
          <span class="font-medium text-neutral-700">{{ t('procurement.fields.vendor') }}</span>
          <span>{{ document?.vendor_name || '—' }}</span>
        </div>
        <label :class="labelClass">
          {{ t('procurement.fields.requester') }}
          <select v-model="model.requester_id" required :class="fieldClass">
            <option :value="null" disabled>{{ t('procurement.fields.select_requester') }}</option>
            <option v-if="model.requester_id && !lookups.users.some(user => user.id === model?.requester_id)" :value="model.requester_id">#{{ model.requester_id }}</option>
            <option v-for="user in lookups.users" :key="user.id" :value="user.id">{{ user.name }}</option>
          </select>
        </label>
        <label :class="labelClass">
          {{ t('procurement.fields.document_date') }}
          <input v-model="model.document_date" type="date" required :readonly="stock" :class="fieldClass" />
        </label>
        <label :class="labelClass">
          {{ t('procurement.fields.buyer') }}
          <select v-model="model.buyer_id" :class="fieldClass">
            <option :value="null">{{ t('procurement.editor.default_buyer') }}</option>
            <option v-if="model.buyer_id && !lookups.users.some(user => user.id === model?.buyer_id)" :value="model.buyer_id">#{{ model.buyer_id }}</option>
            <option v-for="user in lookups.users" :key="user.id" :value="user.id">{{ user.name }}</option>
          </select>
        </label>
        <label :class="labelClass">
          {{ t('procurement.fields.currency') }}
          <select v-model="model.currency_id" required :disabled="stock" :class="fieldClass" @change="updateCurrency">
            <option :value="null" disabled>{{ t('procurement.fields.select_currency') }}</option>
            <option v-if="model.currency_id && !lookups.currencies.some(item => item.id === model?.currency_id)" :value="model.currency_id">#{{ model.currency_id }}</option>
            <option v-for="item in lookups.currencies" :key="item.id" :value="item.id">{{ item.code }}</option>
          </select>
        </label>
        <label v-if="currencyCode !== 'CZK'" :class="labelClass">
          {{ t('procurement.fields.exchange_rate', { currency: currencyCode }) }}
          <input v-model="model.exchange_rate" type="text" inputmode="decimal" pattern="[0-9]{1,10}([.,][0-9]{1,8})?" required :readonly="stock" :class="fieldClass" />
        </label>
        <template v-if="model.kind === 'contract'">
          <label :class="labelClass">
            {{ t('procurement.fields.contract_type') }}
            <select v-model="model.contract_type" :class="fieldClass" @change="model.parent_id = null">
              <option v-for="kind in contractTypes" :key="kind" :value="kind">{{ t(`procurement.contract_type.${kind}`) }}</option>
            </select>
          </label>
          <label :class="labelClass">
            {{ t('procurement.fields.valid_until') }}
            <input v-model="model.valid_until" type="date" :min="model.document_date" :class="fieldClass" />
          </label>
          <label v-if="model.contract_type !== 'framework' && (model.parent_id || availableContracts.length)" :class="labelClass">
            {{ t('procurement.related.addendum') }}
            <select v-model="model.parent_id" :class="fieldClass">
              <option :value="null">{{ t('procurement.related.standalone') }}</option>
              <option v-if="model.parent_id && !availableContracts.some(item => item.id === model?.parent_id)" :value="model.parent_id">
                {{ document?.parent_number || '#' + model.parent_id }}
              </option>
              <option v-for="item in availableContracts" :key="item.id" :value="item.id">{{ item.number }} · {{ item.title }}</option>
            </select>
            <span v-if="model.parent_id" class="text-xs text-neutral-500">{{ t('procurement.related.additional') }}</span>
          </label>
        </template>
        <label v-else-if="model.parent_id || availableFrameworks.length > 0" :class="labelClass">
          {{ t('procurement.fields.framework') }}
          <select v-model="model.parent_id" :class="fieldClass">
            <option :value="null">{{ t('procurement.fields.no_framework') }}</option>
            <option v-if="model.parent_id && !availableFrameworks.some(item => item.id === model?.parent_id)" :value="model.parent_id">
              {{ document?.parent_number || '#' + model.parent_id }}
            </option>
            <option v-for="item in availableFrameworks" :key="item.id" :value="item.id">{{ item.number }} · {{ item.title }}</option>
          </select>
        </label>
        <label :class="[labelClass, 'sm:col-span-2 lg:col-span-3']">
          {{ t('procurement.fields.note') }}
          <textarea v-model.trim="model.note" rows="2" maxlength="10000" :class="fieldClass" />
        </label>
        <label v-if="model.kind === 'contract'" :class="[labelClass, 'sm:col-span-2 lg:col-span-3']">
          {{ t('procurement.fields.attachment') }}
          <input v-model.trim="model.attachment_url" type="url" maxlength="1000" :class="fieldClass" />
        </label>
      </fieldset>
      <fieldset :disabled="saving" class="min-w-0 space-y-3">
        <h2 class="text-lg font-semibold">{{ t('procurement.fields.lines') }}</h2>
        <section v-if="!stock && lookups.dimensions.length" class="grid gap-1 rounded-lg border border-neutral-200 bg-surface p-3 sm:max-w-xl">
          <p class="text-sm font-medium">{{ t('procurement.editor.defaults') }}</p>
          <ProcurementDimensionPicker v-model="defaultDimensions" :dimensions="lookups.dimensions" />
        </section>
        <ProcurementLineEditor v-for="(line, index) in model.lines" :key="lineKeys[index]"
          :model-value="line" :lookups="lookups" :index="index" :currency="currencyCode"
          :stock="stock" :removable="!stock && model.lines.length > 1" :default-requester="model.requester_id"
          @update:model-value="model.lines[index] = $event" @remove="removeLine(index)" />
        <button v-if="!stock" type="button" :class="btnOutline('primary')" @click="addLine">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
          {{ t('procurement.fields.add_line') }}
        </button>
        <details v-if="model.contract_type === 'recurring'" class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-4">
          <summary class="cursor-pointer font-medium">{{ t('procurement.schedule.title') }}</summary>
          <p class="text-sm text-neutral-600">{{ t('procurement.schedule.help') }}</p>
          <div class="grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <label :class="labelClass">
              {{ t('procurement.schedule.first') }}
              <input v-model="firstPayment" type="date" :class="fieldClass" />
            </label>
            <label :class="labelClass">
              {{ t('procurement.schedule.periods') }}
              <input v-model.number="periods" type="number" min="1" max="60" step="1" :class="fieldClass" />
            </label>
            <label :class="labelClass">
              {{ t('procurement.schedule.frequency') }}
              <select v-model.number="frequency" :class="fieldClass">
                <option :value="1">{{ t('procurement.schedule.monthly') }}</option>
                <option :value="3">{{ t('procurement.schedule.quarterly') }}</option>
                <option :value="12">{{ t('procurement.schedule.annually') }}</option>
              </select>
            </label>
            <button type="button" :disabled="!dates.length" :class="btnOutline('primary')" @click="addPayments">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.calendar" /></svg>
              {{ t('procurement.schedule.apply') }}
            </button>
          </div>
        </details>
      </fieldset>
      <p v-if="error" role="alert" class="rounded-md bg-danger-50 p-3 text-sm text-danger-700">{{ error }}</p>
      <div class="flex flex-wrap gap-2">
        <button type="submit" :disabled="saving" :class="btnFilled('primary')">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ t(saving ? 'common.loading' : 'common.save') }}
        </button>
        <RouterLink :to="document ? procurementDetail(document.id) : procurementBack(model.kind)" :class="btnOutline('neutral')">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </RouterLink>
      </div>
    </form>
  </div>
</template>
