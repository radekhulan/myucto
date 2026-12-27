<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { cashApi, type CashRegister } from '@/api/cash'
import {
  cashIntakeApi, type CashIntakeAction, type CashIntakeRequest, type CashIntakePreview,
  type CashIntakeSettings, type CashIntakeResult,
} from '@/api/cashIntake'
import { accountingApi, type ChartAccount } from '@/api/accounting'
import { compactDimensions, type DimensionMap } from '@/api/dimensions'
import { apiErrorMessage } from '@/api/errors'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { useDimensions } from '@/composables/useDimensions'
import { useDemoMode } from '@/composables/useDemoMode'
import { confirmDialog } from '@/composables/useConfirmDialog'
import { formatMoney, formatDate } from '@/composables/useFormat'
import { canUseCashIntake } from '@/composables/useCashIntake'
import { btnFilled, btnOutline, btnOutlineSm, type ActionIcon } from '@/components/ui/buttonStyles'
import { formInput, formLabel } from '@/components/ui/formStyles'
import Modal from '@/components/ui/Modal.vue'
import DateInput from '@/components/ui/DateInput.vue'
import LocalTabs from '@/components/ui/LocalTabs.vue'
import ChartAccountSelect from '@/components/accounting/ChartAccountSelect.vue'
import DimensionFields from '@/components/dimensions/DimensionFields.vue'
import ExtractionReviewModal from './ExtractionReviewModal.vue'

const props = defineProps<{
  invoiceIds: number[]
  source: 'cash' | 'settle' | 'import'
  registerId?: number
  settings?: CashIntakeSettings
  automatic?: boolean
}>()
const emit = defineEmits<{ close: []; converted: [invoiceId: number, cashId: number] }>()
const { t } = useI18n()
const auth = useAuthStore()
const suppliers = useSupplierStore()
const supplierId = suppliers.currentSupplierId
const { blockDemoMutation } = useDemoMode()
const dims = useDimensions()
const showAccounts = computed(() => suppliers.currentSupplier?.accounting_mode === 'double_entry' && auth.canRead('accounting'))
const accounts = ref<ChartAccount[]>([])
const registers = ref<CashRegister[]>([])
const registerId = ref<number | null>(null)
const commonDate = ref('')
const controls = ref<HTMLFieldSetElement>()
const issue = ref(true)
const busy = ref(true)
const error = ref('')
const progress = ref(0)
let alive = true
function current() { return alive && suppliers.currentSupplierId === supplierId && canUseCashIntake(auth) }
onBeforeUnmount(() => { alive = false })
watch(() => suppliers.currentSupplierId, () => { alive = false; emit('close') }, { flush: 'sync' })

interface Row {
  id: number
  selected: boolean
  action: CashIntakeRequest['action']
  account?: string | null
  dimensions?: DimensionMap
  request?: CashIntakeRequest
  preview?: CashIntakePreview
  result?: CashIntakeResult
  error?: string
  dirty?: boolean
}
const rows = ref<Row[]>(Array.from(new Set(props.invoiceIds), id => ({
  id, selected: false, action: props.source === 'settle' ? 'settle' : 'suggest',
})))
const review = ref<Row>()
const edit = ref<Row>()
const tabIcons = { all: 'table', receipt: 'coin', invoice: 'doc', card: 'eye', check: 'bell', duplicate: 'copy', done: 'checkCircle' } as const
type Tab = keyof typeof tabIcons
const tab = ref<Tab>('all')
function excluded(p: CashIntakePreview) {
  return p.duplicate || ['card', 'bank', 'employee', 'refund'].includes(p.kind)
}
function group(row: Row): Tab {
  const p = row.preview
  if (row.result) return 'done'
  if (p?.duplicate) return 'duplicate'
  if (p?.kind === 'card') return 'card'
  if (!p || row.error || p.blocked || ['unknown', 'employee', 'refund'].includes(p.kind)) return 'check'
  return p.action === 'receipt' ? 'receipt' : 'invoice'
}
const tabs = computed(() => (Object.keys(tabIcons) as Tab[]).map(key => ({
  key, icon: tabIcons[key] as ActionIcon,
  label: t('cash_intake.tab_' + key) + ' (' + (key === 'all' ? rows.value.length : rows.value.filter(r => group(r) === key).length) + ')',
})))
const visible = computed(() => rows.value.filter(r => tab.value === 'all' || group(r) === tab.value))
function ready(row: Row) {
  const p = row.preview
  return !!p && !!p.token && !!registerId.value && p.cash_register_id === registerId.value && !row.error
    && !row.result && !row.dirty && !excluded(p) && !p.blocked && p.action !== 'keep' && !!row.request
}
const selectable = computed(() => visible.value.filter(ready))
const allSelected = computed(() => selectable.value.length > 0 && selectable.value.every(r => r.selected))
function toggleVisible() {
  const checked = !allSelected.value
  for (const row of selectable.value) row.selected = checked
}
const selected = computed(() => rows.value.filter(row => row.selected && ready(row)))
const dirty = computed(() => rows.value.filter(row => row.dirty && !row.result))
const total = computed(() => formatMoney(selected.value.reduce((sum, r) => sum + Math.round((r.preview?.total_czk ?? 0) * 100), 0) / 100))
const nInvoices = computed(() => selected.value.filter(row => row.preview?.action === 'settle').length)
const nReceipts = computed(() => selected.value.length - nInvoices.value)
const summary = computed(() => t(issue.value ? 'cash_intake.issue_summary' : 'cash_intake.draft_summary',
  { receipts: nReceipts.value, invoices: nInvoices.value, total: total.value }))
const failures = computed(() => rows.value.filter(r => r.error))
const processed = computed(() => rows.value.filter(r => r.result).length)

function requestFor(row: Row): CashIntakeRequest {
  const settle = row.action === 'settle' || (row.action === 'suggest' && row.preview?.action === 'settle')
  return {
    invoice_id: row.id, action: row.action, issue: settle || issue.value,
    ...(props.source === 'cash' ? { from_cash: true } : {}),
    ...(registerId.value ? { cash_register_id: registerId.value } : {}),
    ...(settle && commonDate.value ? { date: commonDate.value } : {}),
    ...(row.action === 'receipt' && row.account !== undefined ? { expense_account_code: row.account } : {}),
    ...(row.action === 'receipt' && row.dimensions ? { dimensions: compactDimensions(row.dimensions) } : {}),
  }
}

async function preview(row: Row) {
  if (!current() || row.result) return
  const wasSelected = row.selected
  const first = !row.preview
  row.error = undefined
  row.selected = false
  row.request = undefined
  try {
    const request = requestFor(row)
    const p = await cashIntakeApi.preview(request)
    if (!current()) return
    row.preview = p
    row.request = request
    row.dirty = false
    row.selected = ready(row) && (first || wasSelected)
  } catch (e) {
    if (current()) row.error = apiErrorMessage(e)
  }
}

async function refresh(targets: Row[]) {
  if (!current() || busy.value) return
  busy.value = true
  progress.value = 0
  const queue = targets.filter(r => !r.result)
  try {
    async function worker() {
      while (current() && queue.length) {
        const row = queue.shift()
        if (!row) return
        await preview(row)
        progress.value++
      }
    }
    await Promise.all([worker(), worker(), worker()])
  } finally { busy.value = false }
}

async function process(targets: Row[], automatic = false) {
  if (!current() || busy.value || !targets.length || blockDemoMutation()) return
  const dateInput = controls.value?.querySelector('input')
  if (dateInput && !dateInput.reportValidity()) return
  busy.value = true
  progress.value = 0
  try {
    if (!automatic && !await confirmDialog({
      title: t('cash_intake.confirm'),
      message: [summary.value, nReceipts.value ? t('cash_intake.cancel_draft') : '', t('cash_intake.confirm_hint')].filter(Boolean).join(' '),
      confirmLabel: t('cash_intake.process'),
      variant: 'primary',
    })) return
    const sorted = targets.slice().sort((a, b) => (a.preview?.date ?? '').localeCompare(b.preview?.date ?? '') || a.id - b.id)
    for (const row of sorted) {
      if (!current()) return
      if (!ready(row) || !row.request || !row.preview) continue
      try {
        const result = await cashIntakeApi.process({ ...row.request, token: row.preview.token, ...(automatic ? { automatic } : {}) })
        if (!current()) return
        row.result = result
        if (row.preview.action === 'receipt' && result.cash_document_id) emit('converted', row.id, result.cash_document_id)
      } catch (e) {
        if (!current()) return
        row.error = apiErrorMessage(e)
        row.request = undefined
      }
      progress.value++
      row.selected = false
    }
    tab.value = 'all'
    edit.value = undefined
  } finally { busy.value = false }
}

async function init() {
  busy.value = true
  error.value = ''
  try {
    const [list, settings] = await Promise.all([
      cashApi.listRegisters(),
      props.settings ?? cashIntakeApi.settings(),
      showAccounts.value ? accountingApi.listAccounts().then(list => {
        accounts.value = list.filter(account => account.is_active && account.account_code.startsWith('5'))
      }) : undefined,
    ])
    if (!current()) return
    registers.value = list.filter(r => r.is_active && r.currency_code === 'CZK')
    registerId.value = registers.value.find(r => r.id === props.registerId)?.id
      ?? registers.value.find(r => r.id === settings.cash_register_id)?.id
      ?? registers.value.find(r => r.is_default)?.id ?? registers.value[0]?.id ?? null
    busy.value = false
    await refresh(rows.value)
    if (props.automatic && props.source === 'import' && settings.mode === 'auto' && settings.auto_issue && registerId.value
      && settings.cash_register_id === registerId.value && auth.hasCommercialFeatures && !auth.isDemo) {
      await process(selected.value.filter(row => row.preview?.auto_ready && row.preview.kind === 'cash_receipt' && row.preview.action === 'receipt'), true)
    }
  } catch (e) {
    if (current()) error.value = apiErrorMessage(e)
  } finally { busy.value = false }
}
onMounted(init)

function changeAction(row: Row, action: CashIntakeAction) {
  row.action = action
  row.selected = action !== 'keep'
  if (action !== 'receipt') {
    row.account = undefined
    row.dimensions = undefined
  }
  edit.value = undefined
  void refresh([row])
}
function updateCommon() {
  for (const row of rows.value) {
    if (row.result) continue
    if (row.action === 'suggest' && row.preview) row.action = row.preview.action
    row.dirty = true
  }
}
function editReceipt(row: Row) {
  row.action = 'receipt'
  row.dirty = true
}
function afterReview(navigated?: boolean) {
  const row = review.value
  review.value = undefined
  if (navigated) emit('close')
  else if (row) {
    row.account = undefined
    row.dimensions = undefined
    void refresh([row])
  }
}
</script>

<template>
  <Modal :title="t('cash_intake.title')" width-class="max-w-[90rem]" @close="!busy && emit('close')">
    <div class="space-y-4 text-sm">
      <p class="text-neutral-600">{{ t(source === 'settle' ? 'cash_intake.settle_hint' : 'cash_intake.review_hint') }}</p>
      <div v-if="error" class="flex items-center gap-3 text-danger-600" role="alert">
        {{ error }}
        <button type="button" :class="btnOutlineSm('neutral')" @click="init">{{ t('cash_intake.retry') }}</button>
      </div>
      <template v-else>
        <fieldset ref="controls" :disabled="busy" class="flex flex-wrap items-end gap-3">
          <label :class="[formLabel, 'w-full sm:w-72']">{{ t('cash_intake.register') }}
            <select v-model="registerId" :class="formInput" data-test="cash-register" @change="updateCommon">
              <option v-if="!registers.length" :value="null">{{ t('cash_intake.no_register') }}</option>
              <option v-for="reg in registers" :key="reg.id" :value="reg.id">{{ reg.name }} ({{ reg.account_code }})</option>
            </select>
          </label>
          <label :class="[formLabel, 'w-full sm:w-52']">{{ t('cash_intake.date') }}
            <DateInput v-model="commonDate" :class="formInput" :disabled="busy" :placeholder="t('cash_intake.date_default')"
              :aria-label="t('cash_intake.date')" @update:model-value="updateCommon" />
          </label>
          <label v-if="source !== 'settle' || rows.some(r => r.preview?.action === 'receipt')" :class="[formLabel, 'w-full sm:w-60']">
            {{ t('cash_intake.receipts') }}
            <select v-model="issue" :class="formInput" data-test="receipt-issue" @change="updateCommon">
              <option :value="true">{{ t('cash_intake.issue') }}</option>
              <option :value="false">{{ t('cash_intake.draft') }}</option>
            </select>
          </label>
          <button v-if="dirty.length" type="button" :class="btnOutline('primary')" @click="refresh(dirty)">{{ t('cash_intake.refresh') }}</button>
        </fieldset>
        <p class="text-xs text-neutral-500">{{ t('cash_intake.date_hint') }}</p>
        <p v-if="busy" role="status" class="text-primary-700">{{ t('common.loading') }} {{ progress }} / {{ rows.length }}</p>
        <div v-if="processed || failures.length" role="status" class="flex flex-wrap items-center gap-2 rounded-md bg-neutral-50 p-3">
          <strong>{{ t('cash_intake.results', { done: processed, errors: failures.length }) }}</strong>
          <button v-if="failures.length" :disabled="busy" type="button" :class="btnOutlineSm('warning')" @click="refresh(failures)">
            {{ t('cash_intake.retry') }}
          </button>
        </div>
        <LocalTabs v-model="tab" :label="t('cash_intake.title')" :items="tabs">
          <div class="mt-2 flex items-center justify-between gap-3 border-b border-neutral-200 px-2 py-2 text-xs text-neutral-600">
            <label class="inline-flex items-center gap-2">
              <input type="checkbox" class="h-4 w-4 accent-primary-600" :checked="allSelected"
                :disabled="busy || !selectable.length" @change="toggleVisible" />
              {{ t('cash_intake.select_visible') }}
            </label>
            <span>{{ t('cash_intake.selected', { count: selected.length, total }) }}</span>
          </div>
          <p v-if="!visible.length" class="py-6 text-center text-neutral-500">{{ t('cash_intake.empty') }}</p>
          <div v-for="row in visible" :key="row.id" :data-invoice="row.id"
            class="space-y-2 border-b border-neutral-200 px-2 py-3 last:border-0">
            <div class="grid grid-cols-[auto_1fr_auto] items-center gap-x-3 gap-y-2 lg:grid-cols-[auto_minmax(11rem,1.4fr)_minmax(8rem,1fr)_minmax(12rem,1fr)_auto]">
              <input v-model="row.selected" type="checkbox" class="h-4 w-4 accent-primary-600" :disabled="busy || !ready(row)"
                :aria-label="t('cash_intake.select', { number: row.preview?.number || row.id })" />
              <div class="min-w-0">
                <p class="break-words font-medium">{{ row.preview?.vendor || '#' + row.id }}</p>
                <span v-if="row.preview" class="text-xs text-neutral-500">{{ row.preview.number }} · {{ formatDate(row.preview.issue_date) }}</span>
              </div>
              <div v-if="row.preview" class="text-right lg:text-left">
                <div class="font-medium tabular-nums">{{ formatMoney(row.preview.amount, row.preview.currency) }}</div>
                <div v-if="row.preview.currency !== 'CZK'" class="text-xs text-neutral-600">{{ t('cash_intake.fx', { total: formatMoney(row.preview.total_czk) }) }}</div>
                <span class="text-xs text-neutral-500">{{ t('cash_intake.kind_' + row.preview.kind) }}</span>
              </div>
              <div v-if="row.result" class="col-span-3 font-medium text-success-700 lg:col-span-2">
                <RouterLink v-if="row.result.cash_document_id" :to="{ path: '/accounting/cash', query: { document_id: row.result.cash_document_id } }"
                  class="underline" @click="emit('close')">{{ t('cash_intake.result_' + row.result.status) }} #{{ row.result.cash_document_id }}</RouterLink>
                <RouterLink v-else :to="'/purchase-invoices/' + row.id" class="underline" @click="emit('close')">{{ t('cash_intake.result_' + row.result.status) }}</RouterLink>
              </div>
              <template v-else>
                <div class="col-span-3 lg:col-span-1">
                  <select v-if="row.preview && !excluded(row.preview)" :value="row.preview.action" :class="formInput" :disabled="busy"
                    :aria-label="t('cash_intake.action')" @change="changeAction(row, ($event.target as HTMLSelectElement).value as CashIntakeAction)">
                    <option value="keep">{{ t('cash_intake.keep') }}</option>
                    <option value="receipt" :disabled="row.preview.status !== 'draft'">{{ t('cash_intake.receipt') }}</option>
                    <option value="settle">{{ t('cash_intake.settle') }}</option>
                  </select>
                  <span v-else-if="row.preview" class="text-neutral-500">{{ t('cash_intake.skip') }}</span>
                </div>
                <div class="col-span-3 flex flex-wrap items-center gap-2 lg:col-span-1 lg:justify-end">
                  <button v-if="row.preview?.action === 'receipt' && !excluded(row.preview) && (showAccounts || dims.enabled.value)"
                    type="button" :class="btnOutlineSm('neutral')" :disabled="busy" @click="edit = edit === row ? undefined : row">
                    {{ t('cash_intake.coding') }} {{ row.account ?? row.preview.expense_account_code }}
                  </button>
                  <button :disabled="busy" type="button" :class="btnOutlineSm('primary')" @click="review = row">
                    {{ t(row.preview?.has_original ? 'cash_intake.original' : 'cash_intake.review') }}
                  </button>
                </div>
              </template>
            </div>
            <div v-if="!row.result" class="space-y-1 pl-7 text-xs">
              <p v-if="row.error" class="text-danger-600" role="alert">{{ row.error }}</p>
              <p v-if="row.preview?.blocked" class="text-warning-700">{{ row.preview.blocked }}</p>
              <p v-if="row.preview?.reason && row.preview.reason !== row.preview.blocked" class="text-neutral-600">{{ row.preview.reason }}</p>
              <p v-if="row.dirty" class="text-primary-700">{{ t('cash_intake.pending') }}</p>
            </div>
            <div v-if="edit === row && !row.result && row.preview" class="flex flex-wrap items-end gap-3 rounded-md bg-neutral-50 p-3">
              <label v-if="showAccounts" :class="[formLabel, 'w-full sm:w-64']">{{ t('cash_intake.account') }}
                <ChartAccountSelect :accounts="accounts" :disabled="busy" :aria-label="t('cash_intake.account')"
                  :model-value="row.account === undefined ? row.preview.expense_account_code : row.account"
                  @update:model-value="row.account = $event || null; editReceipt(row)" />
              </label>
              <DimensionFields v-if="dims.enabled.value" :model-value="row.dimensions ?? row.preview.dimensions"
                :disabled="busy || !dims.canEdit.value" @update:model-value="row.dimensions = $event; editReceipt(row)" />
              <button type="button" :class="btnOutlineSm('primary')" :disabled="busy || !row.dirty" @click="refresh([row])">{{ t('cash_intake.refresh') }}</button>
            </div>
          </div>
        </LocalTabs>
      </template>
    </div>
    <template #footer>
      <div class="flex w-full flex-wrap items-center justify-end gap-3">
        <span v-if="selected.length" class="mr-auto text-sm">{{ summary }}</span>
        <button type="button" :class="btnOutline('neutral')" :disabled="busy" @click="emit('close')">{{ t('common.close') }}</button>
        <button type="button" :class="btnFilled('primary')" data-test="process-cash" :disabled="busy || !selected.length || !!dirty.length"
          @click="process(selected)">{{ t('cash_intake.process') }}</button>
      </div>
    </template>
  </Modal>
  <ExtractionReviewModal v-if="review" cash-review :invoice-ids="[review.id]" :only-flagged="false" @close="afterReview" />
</template>
