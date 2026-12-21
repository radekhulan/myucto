<script setup lang="ts">
import { computed, onMounted, reactive, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { stockApi, type StockItemSearchResult, type Warehouse } from '@/api/stock'
import { stockTaxApi, type StockTaxIssue, type StockTaxIssueDetail, type StockTaxNorm, type StockTaxAllowanceCreate,
  type StockTaxAllowanceRelease, type StockTaxProof, type StockTaxProtocol, type StockTaxSource,
  type TaxExpenseMethod, type TaxVatMethod } from '@/api/stockTax'
import { apiErrorMessage } from '@/api/errors'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { useDemoMode } from '@/composables/useDemoMode'
import { useChartAccountsForDate } from '@/composables/useChartAccountsForDate'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { appIsoDate, isCalendarIsoDate } from '@/utils/date'
import ChartAccountSelect from '@/components/accounting/ChartAccountSelect.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import DateInput from '@/components/ui/DateInput.vue'
import LocalTabs from '@/components/ui/LocalTabs.vue'
import TabIcon from '@/components/ui/TabIcon.vue'
import { btnOutline } from '@/components/ui/buttonStyles'

const props = defineProps<{ initialDate?: string }>()
const { t } = useI18n()
const auth = useAuthStore()
const suppliers = useSupplierStore()
const { blockDemoMutation } = useDemoMode()
const supplierId = computed(() => suppliers.currentSupplierId)
const canWrite = computed(() => !auth.isClientRole && auth.canWrite('stock') && auth.canWrite('accounting'))
const canPost = computed(() => canWrite.value && auth.canWrite('accounting.journal.post'))
const tabs = [ { key: 'assessments', icon: 'clipboardCheck' }, { key: 'norms', icon: 'book' }, { key: 'allowances', icon: 'archive' } ] as const
type Tab = typeof tabs[number]['key']
const sections = computed(() => tabs.map(item => ({ ...item, label: t(`stock.tax.tabs.${item.key}`) })))
const tab = ref<Tab>('assessments')
const day = props.initialDate || appIsoDate()
const from = ref(`${day.slice(0, 4)}-01-01`)
const to = ref(`${day.slice(0, 4)}-12-31`)
const asOf = ref(day)
const offset = ref(0)
const hasMore = ref(false)
const documents = ref<StockTaxIssue[]>([])
const detail = ref<StockTaxIssueDetail | null>(null)
const norms = ref<StockTaxNorm[]>([])
const matchingNorms = ref<StockTaxNorm[]>([])
const creationRows = ref<StockTaxAllowanceCreate[]>([])
const releaseRows = ref<StockTaxAllowanceRelease[]>([])
const busy = ref(false)
const saving = ref(false)
const error = ref('')
const saved = ref(false)
const confirmation = ref<'assessment' | 'cancel' | 'recovery' | 'cancel_recovery' | 'norm' | 'allowance' | null>(null)
const pendingCancel = ref(0)
const cancelReason = ref('')
const pendingRecoveryCancel = ref(0)
const recovery = reactive({ assessment: 0, journal_entry_id: null as number | null, recovery_on: '', prior_excluded_amount: '', evidence_ref: '' })

function openRecovery(row: StockTaxProof) {
  Object.assign(recovery, { assessment: row.id, journal_entry_id: null, recovery_on: '', evidence_ref: '',
    prior_excluded_amount: row.recoveries.find(entry => entry.cancelled_at === null)?.prior_excluded_amount ?? '' })
  pendingCancel.value = 0
  pendingRecoveryCancel.value = 0
}
let sequence = 0
let itemSequence = 0
const emptyProtocol = (): StockTaxProtocol => ({ cause: '', procedure: '', place: '', disposition: '', responsible_person: '', performed_on: '', time: '', evidence_ref: '', restricted_goods: '' })
const emptySource = (): StockTaxSource => ({ purchase_invoice_item_id: null, invoice_qty: '', stock_qty: '', claimed_vat: '', deduction_until: '', evidence_ref: '' })
const form = reactive({
  income_treatment: '' as '' | TaxExpenseMethod, vat_treatment: '' as '' | TaxVatMethod, reason: '', evidence_ref: '',
  compensation_entry_id: null as number | null, norm_id: null as number | null, damage_basis: '', authority_ref: '',
  gift_requirements_confirmed: false, gift_unit_value: '', vat_document_ref: '', vat_on: '', vat_expense_account: '',
  vat_sources: [] as StockTaxSource[], protocol: emptyProtocol(),
})
const register = reactive({ visible: false, kind: 'create' as 'create' | 'release', creation_id: 0, stock_item_id: null as number | null,
  warehouse_id: null as number | null, date: day, value: '', reason: '', evidence_ref: '', stock_document_id: null as number | null, requestKey: '' })
const itemQuery = ref('')
const itemMatches = ref<StockItemSearchResult[]>([])
const warehouses = ref<Warehouse[]>([])
const expenseAccountId = `stock-tax-vat-expense-${useId()}`
const expenseDate = computed(() => canPost.value && form.vat_treatment === 'section77' && isCalendarIsoDate(form.vat_on) ? form.vat_on : null)
const { accounts: taxAccounts, loading: taxAccountsLoading, failed: taxAccountsFailed, retry: retryTaxAccounts } =
  useChartAccountsForDate(() => expenseDate.value, () => supplierId.value)
const expenseAccounts = computed(() => {
  const active = taxAccounts.value.filter(account => account.is_active)
  const parentIds = new Set(active.map(account => account.parent_id))
  return active.filter(account => account.account_type === 'expense' && !parentIds.has(account.id))
})
const hasVatExpenseAccount = computed(() => expenseAccounts.value.some(account => account.account_code === form.vat_expense_account))
watch([supplierId, expenseDate], () => {
  form.vat_expense_account = ''
})
const active = computed(() => detail.value?.history.some(row => row.cancelled_at === null) ?? false)
const protocolRequired = computed(() => ['shortage', 'damage', 'disposal'].includes(detail.value?.purpose ?? ''))
const incomeChoices = computed<TaxExpenseMethod[]>(() => {
  const choices: TaxExpenseMethod[] = ['nondeductible']
  if (detail.value?.purpose === 'shortage' || detail.value?.purpose === 'damage') choices.push('compensated', 'qualifying_damage')
  if (detail.value?.purpose === 'disposal') choices.push('documented_disposal')
  if (detail.value?.purpose === 'normal_loss') choices.push('approved_norm')
  if (detail.value?.purpose === 'donation') choices.push('promotional_gift')
  return choices
})

async function load(reset = false) {
  if (reset) offset.value = 0
  const request = ++sequence
  error.value = ''
  busy.value = true
  const supplier = supplierId.value
  try {
    if (tab.value === 'assessments') {
      const page = await stockTaxApi.documents(supplier, from.value, to.value, offset.value)
      if (request === sequence) { documents.value = page.rows; hasMore.value = page.has_more }
    } else if (tab.value === 'norms') {
      const result = await stockTaxApi.norms(supplier, asOf.value)
      if (request === sequence) norms.value = result
    } else {
      const result = await stockTaxApi.allowances(supplier, asOf.value)
      if (request === sequence) { creationRows.value = result.creations; releaseRows.value = result.releases }
    }
  } catch (reason) {
    if (request === sequence) error.value = apiErrorMessage(reason, t('stock.tax.error'))
  } finally {
    if (request === sequence) busy.value = false
  }
}

function selectTab(value: Tab) {
  if (value === tab.value || saving.value) return
  tab.value = value
  saved.value = false
  detail.value = null
  register.visible = false
  pendingCancel.value = 0
  void load(true)
}

async function selectIssue(id: number) {
  const request = ++sequence
  const supplier = supplierId.value
  error.value = ''
  busy.value = true
  detail.value = null
  pendingCancel.value = 0
  pendingRecoveryCancel.value = 0
  recovery.assessment = 0
  matchingNorms.value = []
  try {
    const result = await stockTaxApi.document(supplier, id)
    if (request !== sequence) return
    detail.value = result
    Object.assign(form, { income_treatment: '', vat_treatment: '', compensation_entry_id: null, norm_id: null, damage_basis: '',
      authority_ref: '', gift_requirements_confirmed: false, gift_unit_value: '', vat_document_ref: '', reason: '', evidence_ref: '',
      vat_on: '', vat_expense_account: '', vat_sources: [emptySource()], protocol: emptyProtocol() })
    if (result.purpose === 'normal_loss') {
      const available = await stockTaxApi.norms(supplier, result.doc_date)
      if (request === sequence) matchingNorms.value = available.filter(x => x.warehouse_id === result.warehouse_id)
    }
  } catch (reason) {
    if (request === sequence) error.value = apiErrorMessage(reason, t('stock.tax.error'))
  } finally {
    if (request === sequence) busy.value = false
  }
}

async function openRegister(kind: typeof register.kind, creationId = 0) {
  Object.assign(register, { kind, visible: true, creation_id: creationId, stock_item_id: null, warehouse_id: null,
    date: tab.value === 'norms' ? '' : asOf.value, value: '', reason: '', evidence_ref: '', stock_document_id: null, requestKey: crypto.randomUUID() })
  itemQuery.value = ''
  itemMatches.value = []
  if (kind === 'release') return
  try { warehouses.value = await stockApi.listWarehouses(true) }
  catch (reason) { error.value = apiErrorMessage(reason, t('stock.tax.error')) }
}

async function searchItems() {
  if (!itemQuery.value.trim()) return
  const request = ++itemSequence
  try {
    const matches = await stockApi.searchItems(itemQuery.value, 20, register.warehouse_id)
    if (request === itemSequence) itemMatches.value = matches
  } catch (reason) { error.value = apiErrorMessage(reason, t('stock.tax.error')) }
}

const decimal = (input: string) => input.trim().replace(',', '.')

async function save() {
  if (!canWrite.value || saving.value || blockDemoMutation()) return
  if (confirmation.value === 'assessment' && form.vat_treatment === 'section77' && (!canPost.value || !hasVatExpenseAccount.value)) return
  const supplier = supplierId.value
  const current = detail.value
  saving.value = true
  error.value = ''
  saved.value = false
  try {
    if (confirmation.value === 'assessment' && current) {
      await stockTaxApi.approve(supplier, current.id, {
        ...form, gift_unit_value: decimal(form.gift_unit_value), accounting_revision: current.accounting_revision, protocol: protocolRequired.value ? form.protocol : null,
        vat_on: form.vat_treatment === 'section77' ? form.vat_on : null,
        vat_expense_account: form.vat_treatment === 'section77' ? form.vat_expense_account : null,
        vat_sources: form.vat_treatment === 'section77' ? form.vat_sources.map(row => ({ ...row,
          invoice_qty: decimal(row.invoice_qty), stock_qty: decimal(row.stock_qty), claimed_vat: decimal(row.claimed_vat),
        })) : [],
      })
    } else if (confirmation.value === 'cancel') {
      await stockTaxApi.cancel(supplier, pendingCancel.value, cancelReason.value)
    } else if (confirmation.value === 'recovery') {
      await stockTaxApi.approveRecovery(supplier, recovery.assessment, {
        journal_entry_id: recovery.journal_entry_id, recovery_on: recovery.recovery_on,
        prior_excluded_amount: decimal(recovery.prior_excluded_amount), evidence_ref: recovery.evidence_ref,
      })
    } else if (confirmation.value === 'cancel_recovery') {
      await stockTaxApi.cancelRecovery(supplier, pendingRecoveryCancel.value, cancelReason.value)
    } else {
      const shared = { entry_date: register.date, reason: register.reason, evidence_ref: register.evidence_ref }
      if (confirmation.value === 'norm') {
        await stockTaxApi.approveNorm(supplier, { ...shared, warehouse_id: register.warehouse_id, stock_item_id: register.stock_item_id, limit_qty: decimal(register.value) })
      } else {
        await stockTaxApi.approveAllowance(supplier, { ...shared, kind: register.kind, request_key: register.requestKey,
          ...(register.kind === 'create' ? { stock_item_id: register.stock_item_id, warehouse_id: register.warehouse_id, estimated_value: decimal(register.value) }
            : { creation_id: register.creation_id, amount: decimal(register.value), stock_document_id: register.stock_document_id || null }) })
      }
      register.visible = false
      asOf.value = register.date
    }
    await load()
    if (current) await selectIssue(current.id)
    saved.value = true
  } catch (reason) {
    error.value = apiErrorMessage(reason, t('stock.tax.error'))
  } finally {
    saving.value = false
    confirmation.value = null
  }
}

function downloadProtocol(row: StockTaxProof) {
  if (!row.protocol) return
  const doc = row.document_snapshot
  const fields = Object.entries(row.protocol).filter(([, value]) => !!value)
    .map(([key, value]) => `${t(`stock.tax.protocol_fields.${key}`)}: ${key === 'restricted_goods' ? t(`stock.tax.goods_status.${value}`) : value}`)
  const content = [t('stock.tax.protocol'), doc.doc_number, formatDate(doc.doc_date), doc.warehouse, '', ...fields, '',
    ...doc.items.map(item => `${item.sku} · ${item.name} · ${item.qty} · ${formatMoney(item.value_total)}`), '',
    `${t('stock.tax.approved_at')}: ${row.approved_at} · ${t('stock.tax.approved_by')}: ${row.approved_by}`,
    ...(row.cancelled_at ? [`${t('stock.tax.cancelled')}: ${row.cancelled_at} · ${row.cancel_reason ?? ''}`] : []),
  ].join('\n')
  const url = URL.createObjectURL(new Blob([content], { type: 'text/plain;charset=utf-8' }))
  const link = document.createElement('a')
  link.href = url
  link.download = `protokol-${doc.doc_number}.txt`
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}

onMounted(() => { void load() })
</script>

<template>
  <section class="space-y-4 rounded-lg border border-neutral-200 bg-surface p-4" data-test="stock-tax-panel">
    <h2 class="text-base font-semibold">{{ t('stock.tax.title') }}</h2>
    <LocalTabs :model-value="tab" :items="sections" :label="t('stock.tax.title')" @update:model-value="selectTab">
    <div class="space-y-4 pt-3">
    <form class="flex flex-wrap items-end gap-3" @submit.prevent="load(true)">
      <template v-if="tab === 'assessments'">
        <label class="grid gap-1 text-sm">{{ t('stock.tax.from') }}<DateInput v-model="from" :aria-label="t('stock.tax.from')" required /></label>
        <label class="grid gap-1 text-sm">{{ t('stock.tax.to') }}<DateInput v-model="to" :aria-label="t('stock.tax.to')" required /></label>
      </template>
      <label v-else class="grid gap-1 text-sm">{{ t('stock.tax.as_of') }}<DateInput v-model="asOf" :aria-label="t('stock.tax.as_of')" required /></label>
      <button type="submit" :class="btnOutline('neutral')" :disabled="busy"><TabIcon name="search" />{{ t('stock.tax.load') }}</button>
    </form>
    <p v-if="busy" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
    <p v-if="saved" role="status" class="text-sm text-success-700">{{ t('common.saved') }}</p>
    <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>

    <template v-if="tab === 'assessments'">
      <p v-if="!busy && !documents.length" class="text-sm text-neutral-600">{{ t('stock.tax.no_issues') }}</p>
      <ul class="divide-y divide-neutral-200">
        <li v-for="doc in documents" :key="doc.id" class="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
          <span>{{ doc.doc_number }} · {{ formatDate(doc.doc_date) }} · {{ doc.warehouse }} · {{ t(`stock.tax.purpose.${doc.purpose}`) }}</span>
          <button type="button" :class="btnOutline('neutral')" @click="selectIssue(doc.id)"><TabIcon name="clipboardCheck" />{{ t(doc.assessment_id ? 'stock.tax.approved' : 'stock.tax.review') }}</button>
        </li>
      </ul>
      <div v-if="offset || hasMore" class="flex flex-wrap gap-2">
        <button type="button" :class="btnOutline('neutral')" :disabled="offset === 0 || busy" @click="offset -= 50; load()"><TabIcon name="minus" />{{ t('stock.tax.previous') }}</button>
        <button type="button" :class="btnOutline('neutral')" :disabled="!hasMore || busy" @click="offset += 50; load()"><TabIcon name="plus" />{{ t('stock.tax.next') }}</button>
      </div>
      <div v-if="detail" class="space-y-4 rounded-md border border-neutral-200 p-3">
        <h3 class="font-semibold"><RouterLink class="text-primary-700 underline" :to="{ name: 'stock-document-detail', params: { id: detail.id } }">{{ detail.doc_number }}</RouterLink> · {{ detail.warehouse }} · {{ formatMoney(detail.book_cost) }}</h3>
        <ul class="text-sm text-neutral-600">
          <li v-for="item in detail.items" :key="item.id">{{ item.sku }} · {{ item.name }} · {{ item.qty }} · {{ formatMoney(item.value_total) }}</li>
        </ul>
        <article v-for="row in detail.history" :key="row.id" class="space-y-2 border-t border-neutral-200 pt-2 text-sm">
          <p class="font-medium">{{ t(row.cancelled_at ? 'stock.tax.cancelled' : 'stock.tax.approved') }} · {{ row.approved_at }}</p>
          <p>{{ t(`stock.tax.income.${row.income_treatment}`) }} · {{ t('stock.tax.nondeductible') }} {{ formatMoney(row.nondeductible) }}</p>
          <p>{{ t(`stock.tax.vat.${row.vat_treatment}`) }}<template v-if="row.vat_amount"> · −{{ formatMoney(row.vat_amount) }} · {{ formatDate(row.vat_on) }}</template></p>
          <p v-if="row.vat_journal_entry_id">{{ t('stock.tax.journal_entry') }} #{{ row.vat_journal_entry_id }}</p>
          <p>{{ row.proof.reason }} · {{ row.proof.evidence_ref }}</p>
          <p v-if="row.compensation_entry_id">{{ t('stock.tax.compensation') }} #{{ row.compensation_entry_id }} · {{ formatMoney(row.compensation_amount) }}</p>
          <ul v-if="row.recoveries.length" class="space-y-2 pl-4">
            <li v-for="entry in row.recoveries" :key="entry.id">
              {{ t('stock.tax.later_recovery') }} · {{ formatDate(entry.recovery_on) }} · {{ t('stock.tax.journal_entry') }} #{{ entry.journal_entry_id }} · {{ t('stock.tax.recovery_exclusion') }} {{ formatMoney(entry.excluded_amount) }} · {{ entry.evidence_ref }}
              <template v-if="entry.cancelled_at"> · {{ t('stock.tax.cancelled') }} · {{ entry.cancel_reason }}</template>
              <button v-else-if="canWrite" type="button" :class="btnOutline('danger')" @click="pendingRecoveryCancel = entry.id; pendingCancel = 0; recovery.assessment = 0; cancelReason = ''"><TabIcon name="x" />{{ t('stock.tax.cancel_recovery') }}</button>
            </li>
          </ul>
          <p v-if="row.norm_qty">{{ t('stock.tax.norm_use') }} {{ row.norm_qty }}</p>
          <ul v-if="row.vat_sources.length" class="pl-4">
            <li v-for="source in row.vat_sources" :key="source.id">{{ t('stock.tax.vat_source') }} #{{ source.purchase_invoice_item_id }} · {{ source.stock_qty }} · {{ formatMoney(source.claimed_vat) }} · {{ source.evidence_ref }}</li>
          </ul>
          <p v-if="row.cancel_reason">{{ row.cancel_reason }}</p>
          <div class="flex flex-wrap gap-2">
            <button v-if="row.protocol" type="button" :class="btnOutline('neutral')" @click="downloadProtocol(row)"><TabIcon name="download" />{{ t('stock.tax.download_protocol') }}</button>
            <button v-if="canWrite && !row.cancelled_at && Number(row.nondeductible) > 0 && ['shortage', 'damage'].includes(detail.purpose)" type="button" :class="btnOutline('neutral')" @click="openRecovery(row)"><TabIcon name="plus" />{{ t('stock.tax.add_recovery') }}</button>
            <button v-if="canWrite && (!row.vat_journal_entry_id || canPost) && !row.cancelled_at && !row.recoveries.some(entry => !entry.cancelled_at)" type="button" :class="btnOutline('danger')" @click="pendingCancel = row.id; pendingRecoveryCancel = 0; recovery.assessment = 0; cancelReason = ''"><TabIcon name="x" />{{ t('stock.tax.cancel_assessment') }}</button>
          </div>
        </article>
        <form v-if="recovery.assessment" class="space-y-3 rounded-md border border-neutral-200 p-3" @submit.prevent="confirmation = 'recovery'">
          <div class="grid gap-3 sm:grid-cols-2">
            <label class="grid gap-1 text-sm">{{ t('stock.tax.recovery_on') }}<input v-model="recovery.recovery_on" type="date" class="form-input" required /></label>
            <label class="grid gap-1 text-sm">{{ t('stock.tax.compensation') }}<input v-model.number="recovery.journal_entry_id" type="number" min="1" class="form-input" required /></label>
            <label class="grid gap-1 text-sm">{{ t('stock.tax.prior_excluded_amount') }}<input v-model="recovery.prior_excluded_amount" inputmode="decimal" class="form-input" required /></label>
            <label class="grid gap-1 text-sm">{{ t('stock.tax.prior_excluded_evidence') }}<input v-model="recovery.evidence_ref" class="form-input" required maxlength="255" /></label>
          </div>
          <div class="flex flex-wrap gap-2">
            <button :class="btnOutline('primary')" type="submit"><TabIcon name="check" />{{ t('stock.tax.add_recovery') }}</button>
            <button :class="btnOutline('neutral')" type="button" @click="recovery.assessment = 0"><TabIcon name="x" />{{ t('common.cancel') }}</button>
          </div>
        </form>
        <form v-if="pendingCancel || pendingRecoveryCancel" class="flex flex-wrap items-end gap-3" @submit.prevent="confirmation = pendingRecoveryCancel ? 'cancel_recovery' : 'cancel'">
          <label class="grid min-w-0 flex-1 gap-1 text-sm">{{ t('stock.tax.cancel_reason') }}<input v-model="cancelReason" class="form-input" required maxlength="255" /></label>
          <button :class="btnOutline('danger')" type="submit"><TabIcon name="x" />{{ t(pendingRecoveryCancel ? 'stock.tax.cancel_recovery' : 'stock.tax.cancel_assessment') }}</button>
        </form>
        <form v-if="canWrite && !active && detail.status === 'posted'" class="space-y-3" @submit.prevent="confirmation = 'assessment'">
          <div class="grid gap-3 sm:grid-cols-2">
            <label class="grid gap-1 text-sm">{{ t('stock.tax.income_label') }}<select v-model="form.income_treatment" class="form-select w-full" required><option value="">{{ t('stock.tax.choose') }}</option><option v-for="kind in incomeChoices" :key="kind" :value="kind">{{ t(`stock.tax.income.${kind}`) }}</option></select></label>
            <label class="grid gap-1 text-sm">{{ t('stock.tax.vat_label') }}<select v-model="form.vat_treatment" class="form-select w-full" required><option value="">{{ t('stock.tax.choose') }}</option><option value="not_applicable">{{ t('stock.tax.vat.not_applicable') }}</option><option v-if="protocolRequired" value="documented_loss">{{ t('stock.tax.vat.documented_loss') }}</option><option value="external_document">{{ t('stock.tax.vat.external_document') }}</option><option v-if="protocolRequired && canPost" value="section77">{{ t('stock.tax.vat.section77') }}</option></select></label>
          </div>
          <label class="grid gap-1 text-sm">{{ t('stock.tax.reason') }}<textarea v-model="form.reason" class="form-input" rows="2" maxlength="4000" required /></label>
          <label class="grid gap-1 text-sm">{{ t('stock.tax.evidence_ref') }}<input v-model="form.evidence_ref" class="form-input" maxlength="255" required /></label>
          <label v-if="form.income_treatment === 'compensated'" class="grid gap-1 text-sm">{{ t('stock.tax.compensation') }}<input v-model.number="form.compensation_entry_id" class="form-input" type="number" min="1" required /></label>
          <template v-if="form.income_treatment === 'qualifying_damage'">
            <label class="grid gap-1 text-sm">{{ t('stock.tax.damage_basis') }}<select v-model="form.damage_basis" class="form-select" required><option value="">{{ t('stock.tax.choose') }}</option><option value="natural_disaster">{{ t('stock.tax.natural_disaster') }}</option><option value="unknown_offender">{{ t('stock.tax.unknown_offender') }}</option></select></label>
            <label class="grid gap-1 text-sm">{{ t('stock.tax.authority_ref') }}<input v-model="form.authority_ref" class="form-input" maxlength="255" required /></label>
          </template>
          <label v-if="form.income_treatment === 'approved_norm'" class="grid gap-1 text-sm">{{ t('stock.tax.norm_use') }}<select v-model="form.norm_id" class="form-select" required><option :value="null">{{ t('stock.tax.choose') }}</option><option v-for="norm in matchingNorms" :key="norm.id" :value="norm.id">{{ norm.sku }} · {{ norm.item }} · {{ norm.remaining_qty }}</option></select></label>
          <template v-if="form.income_treatment === 'promotional_gift'">
            <label class="grid gap-1 text-sm">{{ t('stock.tax.gift_value') }}<input v-model="form.gift_unit_value" class="form-input" inputmode="decimal" required /></label>
            <label class="flex items-start gap-2 text-sm"><input v-model="form.gift_requirements_confirmed" type="checkbox" required class="mt-0.5" />{{ t('stock.tax.gift_requirements') }}</label>
          </template>
          <fieldset v-if="protocolRequired" class="grid gap-3 rounded-md border border-neutral-200 p-3 sm:grid-cols-2">
            <legend class="px-1 text-sm font-medium">{{ t('stock.tax.protocol') }}</legend>
            <label v-for="field in (['cause','procedure','place','disposition','responsible_person','evidence_ref'] as const)" :key="field" class="grid gap-1 text-sm">{{ t(`stock.tax.protocol_fields.${field}`) }}<input v-model="form.protocol[field]" class="form-input" maxlength="1000" required /></label>
            <label class="grid gap-1 text-sm">{{ t('stock.tax.protocol_fields.performed_on') }}<DateInput v-model="form.protocol.performed_on" :aria-label="t('stock.tax.protocol_fields.performed_on')" required /></label>
            <label class="grid gap-1 text-sm">{{ t('stock.tax.protocol_fields.time') }}<input v-model="form.protocol.time" type="time" class="form-input" required /></label>
            <label v-if="detail.purpose === 'disposal'" class="grid gap-1 text-sm sm:col-span-2">{{ t('stock.tax.protocol_fields.restricted_goods') }}<select v-model="form.protocol.restricted_goods" class="form-select" required><option value="">{{ t('stock.tax.choose') }}</option><option value="not_present">{{ t('stock.tax.goods_status.not_present') }}</option><option value="cannot_be_circulated">{{ t('stock.tax.goods_status.cannot_be_circulated') }}</option></select></label>
          </fieldset>
          <label v-if="form.vat_treatment === 'external_document'" class="grid gap-1 text-sm">{{ t('stock.tax.vat_document_ref') }}<input v-model="form.vat_document_ref" class="form-input" maxlength="255" required /></label>
          <fieldset v-if="form.vat_treatment === 'section77'" class="grid gap-3 rounded-md border border-neutral-200 p-3">
            <legend class="px-1 text-sm font-medium">{{ t('stock.tax.vat.section77') }}</legend>
            <p class="text-sm text-neutral-600">{{ t('stock.tax.vat_instructions') }}</p>
            <label class="grid gap-1 text-sm">{{ t('stock.tax.vat_on') }}<DateInput v-model="form.vat_on" :aria-label="t('stock.tax.vat_on')" required /></label>
            <div class="grid gap-1 text-sm">
              <label :for="expenseAccountId">{{ t('stock.tax.vat_expense_account') }}</label>
              <ChartAccountSelect v-model="form.vat_expense_account" :input-id="expenseAccountId" :accounts="expenseAccounts"
                :loading="taxAccountsLoading" :disabled="!expenseDate || taxAccountsLoading || taxAccountsFailed" :placeholder="t('stock.tax.choose')" />
              <button v-if="taxAccountsFailed" type="button" :class="btnOutline('neutral')" class="justify-self-start" @click="retryTaxAccounts">
                <TabIcon name="cycle" />{{ t('common.retry') }}
              </button>
            </div>
            <div v-for="(row, index) in form.vat_sources" :key="index" class="grid gap-2 border-t border-neutral-200 pt-2 sm:grid-cols-2">
              <div class="grid gap-2">
                <label v-if="detail.vat_candidates.length" class="grid gap-1 text-sm">{{ t('stock.tax.vat_candidates') }}<select class="form-select w-full" :value="row.purchase_invoice_item_id" @change="row.purchase_invoice_item_id = Number(($event.target as HTMLSelectElement).value) || null"><option value="">{{ t('stock.tax.choose') }}</option><option v-for="candidate in detail.vat_candidates" :key="candidate.id" :value="candidate.id">{{ candidate.vendor_invoice_number }} · {{ candidate.sku }} · {{ formatDate(candidate.issue_date) }}</option></select></label>
                <label class="grid gap-1 text-sm">{{ t('stock.tax.vat_source') }}<input v-model.number="row.purchase_invoice_item_id" class="form-input" type="number" min="1" required /></label>
              </div>
              <label v-for="field in (['invoice_qty','stock_qty','claimed_vat','evidence_ref'] as const)" :key="field" class="grid gap-1 text-sm">{{ t(`stock.tax.source_fields.${field}`) }}<input v-model="row[field]" class="form-input" :inputmode="field === 'evidence_ref' ? 'text' : 'decimal'" required /></label>
              <label class="grid gap-1 text-sm">{{ t('stock.tax.deduction_until') }}<DateInput v-model="row.deduction_until" :aria-label="t('stock.tax.deduction_until')" required /></label>
              <button v-if="form.vat_sources.length > 1" type="button" :class="btnOutline('neutral')" @click="form.vat_sources.splice(index, 1)"><TabIcon name="minus" />{{ t('stock.tax.remove_source') }}</button>
            </div>
            <button type="button" :class="btnOutline('neutral')" class="justify-self-start" :disabled="form.vat_sources.length >= 50" @click="form.vat_sources.push(emptySource())"><TabIcon name="plus" />{{ t('stock.tax.add_source') }}</button>
          </fieldset>
          <button type="submit" :class="btnOutline('primary')" :disabled="saving || (form.vat_treatment === 'section77' && !hasVatExpenseAccount)"><TabIcon name="check" />{{ t('stock.tax.approve_assessment') }}</button>
        </form>
      </div>
    </template>

    <template v-else>
      <button v-if="canWrite" type="button" :class="btnOutline('primary')" @click="openRegister('create')"><TabIcon name="plus" />{{ t(tab === 'norms' ? 'stock.tax.approve_norm' : 'stock.tax.create_allowance') }}</button>
      <form v-if="register.visible" class="space-y-3 rounded-md border border-neutral-200 p-3" @submit.prevent="confirmation = tab === 'norms' ? 'norm' : 'allowance'">
        <div v-if="register.kind === 'create'" class="grid gap-3 sm:grid-cols-2">
          <label class="grid gap-1 text-sm">{{ t('stock.tax.warehouse') }}<select v-model="register.warehouse_id" class="form-select" required><option :value="null">{{ t('stock.tax.choose') }}</option><option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option></select></label>
          <label class="grid gap-1 text-sm">{{ t('stock.tax.item_search') }}<span class="flex gap-2"><input v-model="itemQuery" class="form-input min-w-0 flex-1" @keydown.enter.prevent="searchItems" /><button type="button" :class="btnOutline('neutral')" @click="searchItems"><TabIcon name="search" />{{ t('stock.tax.search') }}</button></span></label>
          <label class="grid gap-1 text-sm sm:col-span-2">{{ t('stock.tax.item') }}<select v-model="register.stock_item_id" class="form-select" required><option :value="null">{{ t('stock.tax.choose') }}</option><option v-for="item in itemMatches" :key="item.id" :value="item.id">{{ item.sku }} · {{ item.name }}</option></select></label>
        </div>
        <div class="grid gap-3 sm:grid-cols-2">
          <label class="grid gap-1 text-sm">{{ t(tab === 'norms' ? 'stock.tax.period_start' : 'stock.tax.entry_date') }}<DateInput v-model="register.date" :aria-label="t(tab === 'norms' ? 'stock.tax.period_start' : 'stock.tax.entry_date')" required /></label>
          <label class="grid gap-1 text-sm">{{ t(tab === 'norms' ? 'stock.tax.norm_limit' : register.kind === 'create' ? 'stock.tax.estimated_value' : 'stock.tax.release_amount') }}<input v-model="register.value" class="form-input" inputmode="decimal" required /></label>
        </div>
        <label v-if="register.kind === 'release'" class="grid gap-1 text-sm">{{ t('stock.tax.source_issue') }}<input v-model.number="register.stock_document_id" type="number" min="1" class="form-input" /></label>
        <label class="grid gap-1 text-sm">{{ t('stock.tax.reason') }}<textarea v-model="register.reason" class="form-input" rows="2" maxlength="4000" required /></label>
        <label class="grid gap-1 text-sm">{{ t('stock.tax.evidence_ref') }}<input v-model="register.evidence_ref" class="form-input" maxlength="255" required /></label>
        <div class="flex flex-wrap gap-2"><button type="submit" :class="btnOutline('primary')"><TabIcon name="check" />{{ t('stock.tax.approve') }}</button><button type="button" :class="btnOutline('neutral')" @click="register.visible = false"><TabIcon name="x" />{{ t('common.cancel') }}</button></div>
      </form>
      <ul v-if="tab === 'norms'" class="divide-y divide-neutral-200">
        <li v-for="norm in norms" :key="norm.id" class="space-y-1 py-2 text-sm"><p>{{ norm.sku }} · {{ norm.item }} · {{ norm.warehouse }}</p><p>{{ t('stock.tax.norm_balance', { remaining: norm.remaining_qty, total: norm.limit_qty }) }} · {{ t('stock.tax.period_range', { from: formatDate(norm.starts_on), to: formatDate(norm.ends_on) }) }}</p><p class="text-neutral-600">{{ norm.rationale }} · {{ norm.evidence_ref }}</p></li>
      </ul>
      <template v-else>
        <p class="text-sm text-neutral-600">{{ t('stock.tax.allowance_hint') }}</p>
        <article v-for="row in creationRows" :key="row.id" class="space-y-2 border-t border-neutral-200 pt-2 text-sm">
          <p class="font-medium">{{ row.sku }} · {{ row.item }} · {{ row.warehouse }}</p>
          <p>{{ formatDate(row.entry_date) }} · {{ t('stock.tax.allowance_balance', { remaining: formatMoney(row.remaining_amount), total: formatMoney(row.amount) }) }} · {{ t('stock.tax.journal_entry') }} #{{ row.journal_entry_id }}</p>
          <p>{{ row.reason }} · {{ row.evidence_ref }}</p>
          <ul class="pl-3"><li v-for="release in releaseRows.filter(x => x.creation_id === row.id)" :key="release.id">{{ t('stock.tax.release') }} · {{ formatDate(release.entry_date) }} · {{ formatMoney(release.amount) }} · {{ t('stock.tax.journal_entry') }} #{{ release.journal_entry_id }} · {{ release.evidence_ref }}</li></ul>
          <button v-if="canWrite && Number(row.remaining_amount) > 0" type="button" :class="btnOutline('neutral')" @click="openRegister('release', row.id)"><TabIcon name="minus" />{{ t('stock.tax.release') }}</button>
        </article>
      </template>
    </template>
    </div>
    </LocalTabs>
    <ConfirmDialog v-if="confirmation" :title="t('stock.tax.title')" :message="t(`stock.tax.confirm.${confirmation}`)" :confirm-label="t('stock.tax.approve')" :busy="saving" @confirm="save" @cancel="confirmation = null" />
  </section>
</template>
