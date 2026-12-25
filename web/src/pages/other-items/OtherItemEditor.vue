<script setup lang="ts">
import { computed, onMounted, reactive, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import type { Client } from '@/api/clients'
import { otherItemKindsApi, otherItemsApi, type OtherItemKind, type OtherItemPayload, type OtherItemPostingLine, type OtherItemSide } from '@/api/otherItems'
import { useSupplierStore } from '@/stores/supplier'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { useHotkey } from '@/composables/useHotkey'
import { useDemoMode } from '@/composables/useDemoMode'
import { useChartAccountsForDate } from '@/composables/useChartAccountsForDate'
import { useWindowTitle } from '@/composables/useWindowTitle'
import { formatMoney } from '@/composables/useFormat'
import { appIsoDate } from '@/utils/date'
import { fitsOtherItemSide, isEuroOtherItemBalanceAccount } from '@/utils/otherItemKind'
import { isCounterpartyAccountFormat, joinAccountBankCode } from '@/utils/bankAccount'
import { ICONS, btnFilled, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import { formDateInput, formInput, formTextarea } from '@/components/ui/formStyles'
import DateInput from '@/components/ui/DateInput.vue'
import FieldNote from '@/components/ui/FieldNote.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import ClientFormModal from '@/components/modals/ClientFormModal.vue'
import ClientSearchSelect from '@/components/ui/ClientSearchSelect.vue'
import ChartAccountSelect from '@/components/accounting/ChartAccountSelect.vue'
import OtherItemPostingLines from '@/components/accounting/OtherItemPostingLines.vue'
import DimensionFields from '@/components/dimensions/DimensionFields.vue'
import { useDocumentDimensions } from '@/composables/useDocumentDimensions'
import PendingDocumentsPanel, { commitPendingDocuments, type PendingDocuments } from '@/components/documents/PendingDocumentsPanel.vue'
import LinkedDocumentsPanel from '@/components/documents/LinkedDocumentsPanel.vue'
import { OTHER_ITEM_DEFAULT_FOLDER, otherItemSettingsApi, resolveOtherItemFolder } from '@/api/otherItemSettings'
import { DRAFT_ACCRUAL_ERRORS, accrualErrorKey, accrualPeriodErrorKey } from './accrualError'
import AccrualSuggestionHint from '@/components/accounting/AccrualSuggestionHint.vue'
import { detectAccrualPeriod } from '@/utils/accrualPeriod'
import { useUnsavedGuard } from '@/composables/useUnsavedGuard'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const supplier = useSupplierStore()
const auth = useAuthStore()
const toast = useToast()
const { blockDemoMutation } = useDemoMode()
const editId = computed(() => Number(route.params.id || 0))
const isEdit = computed(() => editId.value > 0)
const isDoubleEntry = computed(() => supplier.currentSupplier?.accounting_mode === 'double_entry')
const docDims = useDocumentDimensions('other-items')
const dimsReady = ref(false)
const loading = ref(false)
const saving = ref(false)
const partnerModalOpen = ref(false)
const splitPosting = ref(false)
const postingLines = ref<OtherItemPostingLine[]>([])
const kinds = ref<OtherItemKind[]>([])
/** Druh, který koncept nese z uložení — zůstává ve výběru, i když ho mezitím skryli. */
const storedKind = ref<string | null>(null)
const today = appIsoDate()
const canReadDocuments = computed(() => auth.canRead('documents'))
const pendingDocuments = ref<PendingDocuments>({ files: [], existing: [] })
const folderTemplate = ref(OTHER_ITEM_DEFAULT_FOLDER)
const editorForm = ref<HTMLFormElement | null>(null)
const czkTotalId = useId()
const splitRateHintId = useId()
const form = reactive({
  side: (route.query.side === 'receivable' ? 'receivable' : 'payable') as OtherItemSide,
  kind: 'other',
  title: '',
  partner_id: null as number | null,
  partner_name: '',
  issued_on: today,
  accounting_on: today,
  due_on: today,
  accrual_from: null as string | null,
  accrual_to: null as string | null,
  amount: null as number | null,
  currency: 'CZK',
  exchange_rate: null as number | '' | null,
  variable_symbol: '',
  counterparty_account: '',
  account_code: '',
  counter_account_code: '',
  note: '',
})

const { accounts, loading: accountsLoading, failed: accountsFailed, retry: retryAccounts } = useChartAccountsForDate(
  () => isDoubleEntry.value && dimsReady.value && !loading.value ? (form.accounting_on || form.issued_on || null) : null,
  () => supplier.currentSupplierId,
)
const accountsUnavailable = computed(() => accountsLoading.value || accountsFailed.value)

const isForeign = computed(() => form.currency !== 'CZK')
const exchangeRate = computed(() => isForeign.value && form.exchange_rate !== '' ? form.exchange_rate : null)
const validExchangeRate = computed(() => exchangeRate.value === null || (
  Number.isFinite(exchangeRate.value) && exchangeRate.value > 0
  && exchangeRate.value < 10000000000 && Number(exchangeRate.value.toFixed(8)) === exchangeRate.value
))
const postingAmountCzk = computed(() => {
  const rate = isForeign.value ? exchangeRate.value : 1
  if (rate === null || !validExchangeRate.value || !form.amount) return null
  return Math.round(Number(form.amount) * rate * 100) / 100
})
const splitRequiresRate = computed(() => isForeign.value && exchangeRate.value === null)

type FieldKey = 'title' | 'issued_on' | 'due_on' | 'amount' | 'exchange_rate' | 'variable_symbol' | 'counterparty_account' | 'posting_lines' | 'accrual'
/** Chyby u polí zůstávají vidět, dokud uživatel pole neopraví (toast by zmizel dřív, než ho najde). */
const fieldErrors = reactive<Partial<Record<FieldKey, string>>>({})
/** Trvalá hláška nad formulářem: souhrn chyb polí nebo odmítnutí serverem. */
const formError = ref('')
/** Úpravu konceptu nejde načíst: formulář se nenabídne, jen opakování. */
const loadFailed = ref(false)
// Souhrn „opravte zvýrazněná pole“ zmizí, jakmile je opravené poslední z nich.
watch(() => Object.keys(fieldErrors).length, count => {
  if (count === 0 && formError.value === t('other_items.errors.form_invalid')) formError.value = ''
})

useWindowTitle(() => t(isEdit.value ? 'other_items.edit' : 'other_items.new'), () => form.title.trim() || null)
useHotkey('ctrl+s', event => {
  if (partnerModalOpen.value) return
  event.preventDefault()
  editorForm.value?.requestSubmit()
})

const BUILTIN_KINDS = ['rent', 'deposit', 'loan', 'insurance', 'fee', 'claim'] as const
// Vlastní druh se ve výběru odliší předponou, vestavěné druhy zůstávají kódem.
const CUSTOM_PREFIX = 'custom:'
// Skrytý druh se nenabízí; koncept, který ho už nese, ho ve výběru vidí dál.
const offered = (kind: OtherItemKind | undefined, value: string) => !kind || kind.is_active || value === storedKind.value
const kindChoices = computed(() => [
  ...BUILTIN_KINDS.filter(code => offered(
    kinds.value.find(kind => kind.builtin && kind.side === form.side && kind.builtin_code === code), code)),
  'other',
])
const customKindChoices = computed(() => kinds.value.filter(kind =>
  !kind.builtin && kind.side === form.side && offered(kind, `${CUSTOM_PREFIX}${kind.id}`)))
const accountChoices = computed(() => accounts.value.filter(a => a.is_active).sort((a, b) => a.account_code.localeCompare(b.account_code)))
const balanceAccountChoices = computed(() => accountChoices.value.filter(a =>
  fitsOtherItemSide(a, form.side)
    && (form.currency !== 'EUR' || isEuroOtherItemBalanceAccount(a.account_code)),
))
/** Druh vybraný ve formuláři (vestavěný má řádek až po první změně nastavení). */
const selectedKind = computed(() => form.kind.startsWith(CUSTOM_PREFIX)
  ? kinds.value.find(kind => !kind.builtin && `${CUSTOM_PREFIX}${kind.id}` === form.kind)
  : kinds.value.find(kind => kind.builtin && kind.side === form.side && kind.builtin_code === form.kind))
/** Aktivní profil vzniku druhu: prázdný účet položky a protiúčet doplní při zaúčtování. */
const originProfile = computed(() => {
  const profile = selectedKind.value?.posting_profiles?.origin ?? null
  return profile && profile.is_active !== false ? profile : null
})
const inheritedAccount = computed(() =>
  originProfile.value?.[form.side === 'receivable' ? 'debit_account_code' : 'credit_account_code'] ?? null)
const inheritedCounter = computed(() =>
  originProfile.value?.[form.side === 'receivable' ? 'credit_account_code' : 'debit_account_code'] ?? null)
const vatCounterWarning = computed(() => isDoubleEntry.value && (splitPosting.value
  ? postingLines.value.some(line => /^(343|349)/.test(line.account_code?.trim() ?? ''))
  : /^(343|349)/.test((form.counter_account_code || inheritedCounter.value || '').trim())))
const accountPlaceholder = computed(() => inheritedAccount.value
  ? t('other_items.posting.inherited_placeholder', { account: inheritedAccount.value })
  : t('other_items.posting.default_placeholder', { account: form.side === 'receivable' ? '315' : '325' }))
const counterPlaceholder = computed(() => inheritedCounter.value
  ? t('other_items.posting.inherited_placeholder', { account: inheritedCounter.value })
  : t('other_items.choose_account'))

const documentFolderPath = computed(() => resolveOtherItemFolder(folderTemplate.value, form.issued_on))

const canSaveKindProfile = computed(() => auth.canWrite('other_items'))
const savingSuggestion = ref(false)
/** Návrh kontace vzniku se nabízí jen druhu bez uloženého profilu vzniku a při prázdných účtech. */
const originSuggestion = computed(() => {
  const kind = selectedKind.value
  const suggestion = kind?.posting_suggestion
  if (!isDoubleEntry.value || splitPosting.value || !kind || !suggestion?.available) return null
  if (kind.posting_profiles?.origin || form.account_code || form.counter_account_code) return null
  const receivable = form.side === 'receivable'
  const account = receivable ? suggestion.debit_account_code : suggestion.credit_account_code
  if (form.currency === 'EUR' && !isEuroOtherItemBalanceAccount(account)) return null
  return {
    debit: suggestion.debit_account_code,
    credit: suggestion.credit_account_code,
    account,
    counter: receivable ? suggestion.credit_account_code : suggestion.debit_account_code,
  }
})
function applySuggestion() {
  const suggestion = originSuggestion.value
  if (!suggestion) return
  form.account_code = suggestion.account
  form.counter_account_code = suggestion.counter
}
async function saveSuggestionAsDefault() {
  const kind = selectedKind.value
  const suggestion = originSuggestion.value
  if (!kind || !suggestion || savingSuggestion.value || blockDemoMutation()) return
  savingSuggestion.value = true
  try {
    await otherItemKindsApi.savePostingProfiles(kind, {
      origin: {
        debit_account_code: suggestion.debit,
        credit_account_code: suggestion.credit,
        description_template: null,
        dimensions: [],
        is_active: true,
      },
    })
    kinds.value = await otherItemKindsApi.list()
    toast.success(t('other_items.posting.kinds.saved'))
  } catch (error: any) {
    toast.error(error?.response?.data?.error?.message || t('common.error'))
  } finally {
    savingSuggestion.value = false
  }
}

// Výchozí dimenze z profilu druhu doplní nový doklad tam, kde typ ještě nemá hodnotu.
watch(() => [form.kind, dimsReady.value, originProfile.value] as const, () => {
  if (isEdit.value || !dimsReady.value || !originProfile.value?.dimensions?.length) return
  const header = { ...docDims.header.value }
  let changed = false
  for (const row of originProfile.value.dimensions) {
    if (!header[row.type_id]) {
      header[row.type_id] = row.value_id
      changed = true
    }
  }
  if (changed) docDims.header.value = header
})

/**
 * Druh a účty patří jedné straně, změna strany je proto vymaže. Když už jsou vyplněné,
 * zeptá se dřív, než o ně uživatel přijde; po odmítnutí zůstane původní strana.
 */
function onSideChange(event: Event) {
  const select = event.target as HTMLSelectElement
  const next = select.value as OtherItemSide
  const filled = form.kind !== 'other' || !!form.account_code || !!form.counter_account_code || splitPosting.value
    || !!form.accrual_from || !!form.accrual_to
  if (filled && !window.confirm(t('other_items.side_change_confirm'))) {
    select.value = form.side
    return
  }
  form.side = next
  form.kind = 'other'
  form.account_code = ''
  form.counter_account_code = ''
  splitPosting.value = false
  postingLines.value = []
  // Období rozlišení je u pohledávky výnos, u závazku náklad: se stranou mění význam.
  // Návrat na uloženou stranu vrátí uložené období (jinak by se uložilo jako změna).
  const stored = storedAccrual.value
  form.accrual_from = stored && stored.side === form.side ? stored.from : null
  form.accrual_to = stored && stored.side === form.side ? stored.to : null
}
function startSplitPosting() {
  if (splitRequiresRate.value) return
  postingLines.value = [
    { account_code: form.counter_account_code, amount: postingAmountCzk.value ?? 0 },
    { account_code: '', amount: 0 },
  ]
  splitPosting.value = true
}
function stopSplitPosting() {
  form.counter_account_code = postingLines.value[0]?.account_code || ''
  postingLines.value = []
  splitPosting.value = false
  delete fieldErrors.posting_lines
}
function onPartnerNameInput() {
  form.partner_id = null
}
function onPartnerCreated(client: Client) {
  partnerModalOpen.value = false
  form.partner_id = client.id
  onPartnerSelected(client)
}
function onPartnerSelected(client: Client | null) {
  form.partner_name = client?.company_name || ''
}

function retryLoad() {
  loadFailed.value = false
  formError.value = ''
  void load()
}

async function load() {
  loading.value = true
  try {
    const requests: Promise<unknown>[] = []
    requests.push(otherItemKindsApi.list().then(value => { kinds.value = value }))
    if (canReadDocuments.value) requests.push(otherItemSettingsApi.get().then(value => { folderTemplate.value = value.document_folder }, () => {}))
    if (isEdit.value) requests.push(otherItemsApi.get(editId.value).then(item => {
      if (item.status !== 'draft') {
        void router.replace({ name: 'other-item-detail', params: { id: editId.value } })
        return
      }
      form.side = item.side
      form.kind = item.kind_id ? `${CUSTOM_PREFIX}${item.kind_id}` : item.kind
      storedKind.value = form.kind
      form.title = item.title
      form.partner_id = item.partner_id ?? null
      form.partner_name = item.partner_name || ''
      form.issued_on = item.issued_on || today
      form.accounting_on = item.accounting_on || item.issued_on || today
      form.due_on = item.due_on || today
      form.accrual_from = item.accrual_from ? item.accrual_from.slice(0, 10) : null
      form.accrual_to = item.accrual_to ? item.accrual_to.slice(0, 10) : null
      storedAccrual.value = { side: item.side, from: form.accrual_from, to: form.accrual_to }
      form.amount = Number(item.amount)
      form.currency = item.currency
      form.exchange_rate = item.currency !== 'CZK' && item.exchange_rate != null ? Number(item.exchange_rate) : null
      form.variable_symbol = item.variable_symbol || ''
      form.counterparty_account = joinAccountBankCode(item.counterparty_account, item.counterparty_bank_code)
      form.account_code = item.account_code || ''
      form.counter_account_code = item.counter_account_code || ''
      const lines = item.posting_lines || []
      splitPosting.value = lines.length > 1
      postingLines.value = splitPosting.value ? lines.map(line => ({ account_code: line.account_code, amount: Number(line.amount) })) : []
      if (!splitPosting.value && lines.length === 1) form.counter_account_code = lines[0].account_code
      form.note = item.note || ''
    }))
    if (isEdit.value) requests.push(docDims.load(editId.value))
    await Promise.all(requests)
  } catch (error: any) {
    formError.value = error?.response?.data?.error?.message || t('common.error')
    // Bez načteného konceptu by uložení přepsalo jeho účty, rozpad i poznámku výchozími hodnotami.
    if (isEdit.value) loadFailed.value = true
  } finally {
    loading.value = false
    dimsReady.value = true
  }
}

// Výchozí dimenze protistrany doplní prázdné typy hlavičky.
docDims.watchDefaults(
  () => ({ client_id: form.partner_id }),
  () => dimsReady.value,
  () => !isEdit.value,
)

// Opravené pole chybu ztratí hned, ne až při dalším uložení.
watch(() => form.title, () => { delete fieldErrors.title })
watch(() => form.issued_on, () => { delete fieldErrors.issued_on })
watch(() => form.due_on, () => { delete fieldErrors.due_on })
// Platnost rozpadu závisí i na částce, proto ji oprava částky také ruší.
watch(() => form.amount, () => { delete fieldErrors.amount; delete fieldErrors.posting_lines })
watch([() => form.currency, exchangeRate], () => { delete fieldErrors.exchange_rate; delete fieldErrors.posting_lines })
watch(() => form.variable_symbol, () => { delete fieldErrors.variable_symbol })
watch(() => form.counterparty_account, () => { delete fieldErrors.counterparty_account })
watch(postingLines, () => { delete fieldErrors.posting_lines }, { deep: true })
watch(() => [form.accrual_from, form.accrual_to, form.side], () => { delete fieldErrors.accrual })

// Období rozlišení jen v podvojném účetnictví: u pohledávky výnos (384), u závazku náklad (381).
const showAccrualFields = computed(() => isDoubleEntry.value)
// Uložená strana a období konceptu (jen editace).
const storedAccrual = ref<{ side: string, from: string | null, to: string | null } | null>(null)
// Návrh období z názvu položky (jako u řádků faktur); zamítnutí platí pro konkrétní text.
const accrualDismissedFor = ref<string | null>(null)
const accrualSuggestion = computed(() => {
  if (!showAccrualFields.value || form.accrual_from || form.accrual_to || accrualDismissedFor.value === form.title) return null
  return detectAccrualPeriod(form.title)
})
function applyAccrualSuggestion() {
  // Návrh se po zápisu prvního data přepočítá na null: převzít ho celý předem.
  const suggestion = accrualSuggestion.value
  if (!suggestion) return
  form.accrual_from = suggestion.from
  form.accrual_to = suggestion.to
}

function validate(): boolean {
  for (const key of Object.keys(fieldErrors) as FieldKey[]) delete fieldErrors[key]
  if (!form.title.trim()) fieldErrors.title = t('other_items.errors.required')
  if (!form.issued_on) fieldErrors.issued_on = t('other_items.errors.required')
  if (!form.due_on) fieldErrors.due_on = t('other_items.errors.required')
  if (!form.amount || form.amount <= 0) fieldErrors.amount = t('other_items.errors.amount_positive')
  if (!validExchangeRate.value) fieldErrors.exchange_rate = t('other_items.errors.exchange_rate_invalid')
  if (splitPosting.value && (postingLines.value.some(line => !line.account_code || !Number.isFinite(line.amount) || line.amount <= 0)
    || postingLines.value.reduce((sum, line) => sum + Math.round(line.amount * 100), 0) !== Math.round(Number(postingAmountCzk.value) * 100))) {
    fieldErrors.posting_lines = t(splitRequiresRate.value ? 'other_items.posting_lines_require_rate' : 'other_items.posting_lines_invalid')
  }
  // `novalidate` vypíná nativní pattern, VS se proto kontroluje tady stejně jako na serveru.
  if (form.variable_symbol.trim() && !/^[0-9]+$/.test(form.variable_symbol.trim())) {
    fieldErrors.variable_symbol = t('other_items.errors.variable_symbol_digits')
  }
  if (form.counterparty_account.trim() && !isCounterpartyAccountFormat(form.counterparty_account)) {
    fieldErrors.counterparty_account = t('other_items.counterparty_account_invalid')
  }
  const accrualKey = showAccrualFields.value ? accrualPeriodErrorKey(form.accrual_from, form.accrual_to) : null
  if (accrualKey) fieldErrors.accrual = t(accrualKey)
  return Object.keys(fieldErrors).length === 0
}

async function save() {
  if (saving.value || partnerModalOpen.value || blockDemoMutation()) return
  formError.value = ''
  if (!validate()) {
    formError.value = t('other_items.errors.form_invalid')
    return
  }
  const customKindId = form.kind.startsWith(CUSTOM_PREFIX) ? Number(form.kind.slice(CUSTOM_PREFIX.length)) : null
  const payload: OtherItemPayload = {
    side: form.side,
    kind: customKindId ? 'other' : form.kind,
    kind_id: customKindId,
    title: form.title.trim(),
    partner_id: form.partner_id,
    partner_name: form.partner_name.trim() || null,
    issued_on: form.issued_on,
    accounting_on: form.accounting_on || form.issued_on,
    due_on: form.due_on,
    // Přepnutí strany období vymaže (onSideChange). V daňové evidenci je pole skryté a jde
    // uložené období beze změny (server ho ponechá, rozpouští se z něj).
    accrual_from: form.accrual_from || null,
    accrual_to: form.accrual_to || null,
    // Období v editoru vždy patří zvolené straně: shodné s uloženým po změně strany server nezahodí.
    accrual_side: form.side,
    currency: form.currency,
    exchange_rate: exchangeRate.value,
    amount: Number(form.amount),
    variable_symbol: form.variable_symbol.trim() || null,
    // Kód banky jde v čísle za lomítkem; uložený kód by u nového účtu nebo IBANu odporoval.
    counterparty_account: form.counterparty_account.trim() || null,
    counterparty_bank_code: null,
    account_code: isDoubleEntry.value ? form.account_code || null : null,
    counter_account_code: isDoubleEntry.value && !splitPosting.value ? form.counter_account_code || null : null,
    // Úprava je částečná — bez rozpadu se posílá prázdný seznam, jinak by zůstal uložený.
    posting_lines: isDoubleEntry.value && splitPosting.value ? postingLines.value : [],
    note: form.note.trim() || null,
  }
  saving.value = true
  try {
    const result = isEdit.value ? await otherItemsApi.update(editId.value, payload) : await otherItemsApi.create(payload)
    await docDims.save(isEdit.value ? editId.value : Number(result.id))
    if (!isEdit.value && (pendingDocuments.value.files.length || pendingDocuments.value.existing.length)) {
      const { failed } = await commitPendingDocuments(pendingDocuments.value, 'other_item', Number(result.id), documentFolderPath.value)
      pendingDocuments.value = { files: [], existing: [] }
      if (failed > 0) toast.error(t('pending_documents.failed', { count: failed }))
    }
    toast.success(t('common.saved'))
    unsaved.markSaved()
    await router.push({ name: 'other-item-detail', params: { id: result.source_id || result.id } })
  } catch (error: any) {
    const key = accrualErrorKey(error, DRAFT_ACCRUAL_ERRORS)
    if (key && showAccrualFields.value) fieldErrors.accrual = t(key)
    formError.value = key ? t(key) : error?.response?.data?.error?.message || t('common.error')
  } finally {
    saving.value = false
  }
}

const formReady = ref(false)
const unsaved = useUnsavedGuard({
  ready: () => formReady.value && !loading.value,
  state: () => ({ form, split: splitPosting.value, lines: postingLines.value,
    documents: [pendingDocuments.value.files.map(file => [file.name, file.size]), pendingDocuments.value.existing] }),
})
onMounted(async () => {
  try { await load() } finally { formReady.value = true }
})
</script>

<template>
  <div>
    <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
      <div>
        <RouterLink :to="isEdit ? { name: 'other-item-detail', params: { id: editId } } : { name: 'other-items' }" class="text-sm text-primary-700 hover:underline">← {{ t('other_items.back') }}</RouterLink>
        <h1 class="mt-1 text-2xl font-semibold">{{ t(isEdit ? 'other_items.edit' : 'other_items.new') }}</h1>
        <p v-if="!isEdit && canReadDocuments && auth.canWrite('documents.move')" class="mt-0.5 text-sm text-neutral-500" data-test="form-hint">{{ t('other_items.form_hint') }}</p>
      </div>
    </div>
    <div v-if="loading" class="py-12 text-center text-sm text-neutral-500">{{ t('common.loading') }}</div>
    <EmptyState v-else-if="loadFailed" boxed variant="failed" :message="formError || undefined" @action="retryLoad" />
    <form v-else ref="editorForm" class="max-w-5xl space-y-4" novalidate @submit.prevent="save">
      <p v-if="formError" role="alert" class="rounded-md border border-danger-500/40 bg-danger-50 p-3 text-sm text-danger-600" data-test="form-error">{{ formError }}</p>
      <section class="rounded-lg border border-neutral-200 bg-surface p-4 shadow-sm">
        <h2 class="mb-4 text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('other_items.details') }}</h2>
        <div class="grid items-start gap-4 sm:grid-cols-2">
          <label class="text-sm font-medium">{{ t('other_items.side_label') }}<RequiredMark />
            <select :value="form.side" :class="['mt-1 block', formInput]" data-test="editor-side" @change="onSideChange">
              <option value="receivable">{{ t('other_items.side.receivable') }}</option>
              <option value="payable">{{ t('other_items.side.payable') }}</option>
            </select>
          </label>
          <label class="text-sm font-medium">{{ t('other_items.kind_label') }}<RequiredMark />
            <select v-model="form.kind" :class="['mt-1 block', formInput]">
              <option v-for="kind in kindChoices" :key="kind" :value="kind">{{ t(`other_items.kind_by_side.${form.side}.${kind}`) }}</option>
              <optgroup v-if="customKindChoices.length" :label="t('other_items.kinds.custom_group')">
                <option v-for="kind in customKindChoices" :key="`${CUSTOM_PREFIX}${kind.id}`" :value="`${CUSTOM_PREFIX}${kind.id}`">{{ kind.name }}</option>
              </optgroup>
            </select>
          </label>
          <label class="text-sm font-medium sm:col-span-2">{{ t('other_items.item') }}<RequiredMark />
            <input v-model="form.title" maxlength="255" :aria-invalid="!!fieldErrors.title" :class="['mt-1 block', formInput, fieldErrors.title ? 'border-danger-500' : '']" data-test="editor-title" />
            <FieldNote :error="fieldErrors.title" />
          </label>
          <div class="text-sm font-medium sm:col-span-2">
            <div class="flex items-end gap-2">
              <label class="min-w-0 flex-1">{{ t('other_items.partner_directory') }}
                <ClientSearchSelect v-model="form.partner_id" :selected-label="form.partner_name" :role="form.side === 'payable' ? 'vendors' : 'customers'" class="mt-1 block" @selected="onPartnerSelected" />
              </label>
              <button v-if="auth.canWrite('clients.create')" type="button" :class="[btnOutline('primary'), 'shrink-0']" :disabled="saving"
                data-test="new-partner" :aria-label="t('other_items.new_partner')" :title="t('other_items.new_partner')" @click="partnerModalOpen = true">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
                <span class="hidden sm:inline">{{ t('other_items.new_partner') }}</span>
              </button>
            </div>
          </div>
          <label class="text-sm font-medium sm:col-span-2">{{ t('other_items.partner') }}
            <input v-model="form.partner_name" maxlength="190" :class="['mt-1 block', formInput]" @input="onPartnerNameInput" />
          </label>
          <label class="text-sm font-medium">{{ t('other_items.issued_on') }}<RequiredMark />
            <DateInput v-model="form.issued_on" :aria-invalid="!!fieldErrors.issued_on" :class="['mt-1 block', formDateInput, fieldErrors.issued_on ? 'border-danger-500' : '']" data-test="editor-issued-on" />
            <FieldNote :error="fieldErrors.issued_on" />
          </label>
          <label class="text-sm font-medium">{{ t('other_items.due_on') }}<RequiredMark />
            <DateInput v-model="form.due_on" :aria-invalid="!!fieldErrors.due_on" :class="['mt-1 block', formDateInput, fieldErrors.due_on ? 'border-danger-500' : '']" data-test="editor-due-on" />
            <FieldNote :error="fieldErrors.due_on" />
          </label>
          <label class="text-sm font-medium">{{ t('other_items.amount') }}<RequiredMark />
            <input v-model.number="form.amount" type="number" min="0.01" step="0.01" :aria-invalid="!!fieldErrors.amount" :class="['mt-1 block text-right', formInput, fieldErrors.amount ? 'border-danger-500' : '']" data-test="editor-amount" />
            <FieldNote :error="fieldErrors.amount" />
          </label>
          <label class="text-sm font-medium">{{ t('other_items.currency') }}
            <select v-model="form.currency" :class="['mt-1 block', formInput]" data-test="editor-currency">
              <option value="CZK">CZK</option>
              <option value="EUR">EUR</option>
              <option v-if="form.currency !== 'CZK' && form.currency !== 'EUR'" :value="form.currency" disabled>{{ form.currency }}</option>
            </select>
          </label>
          <template v-if="isForeign">
            <label class="text-sm font-medium">{{ t('other_items.exchange_rate') }}
              <input v-model.number="form.exchange_rate" type="number" min="0.00000001" step="0.00000001"
                :aria-invalid="!!fieldErrors.exchange_rate" :class="['mt-1 block text-right', formInput, fieldErrors.exchange_rate ? 'border-danger-500' : '']"
                data-test="editor-exchange-rate" />
              <FieldNote :error="fieldErrors.exchange_rate" />
              <span v-if="!fieldErrors.exchange_rate" class="mt-1 block text-xs font-normal text-neutral-500">
                {{ t('other_items.exchange_rate_draft_hint') }}
              </span>
            </label>
            <div class="text-sm font-medium">
              <label :for="czkTotalId">{{ t('other_items.amount_czk') }}</label>
              <output :id="czkTotalId" :class="['mt-1 block bg-neutral-50 text-right tabular-nums', formInput]" data-test="editor-amount-czk">
                {{ formatMoney(postingAmountCzk, 'CZK') }}
              </output>
            </div>
          </template>
          <label class="text-sm font-medium">{{ t('other_items.variable_symbol') }}
            <input v-model="form.variable_symbol" maxlength="20" inputmode="numeric" pattern="[0-9]*" :aria-invalid="!!fieldErrors.variable_symbol" :class="['mt-1 block', formInput, fieldErrors.variable_symbol ? 'border-danger-500' : '']" data-test="editor-vs" />
            <FieldNote :error="fieldErrors.variable_symbol" />
          </label>
          <label class="text-sm font-medium">{{ t('other_items.counterparty_account') }}
            <input v-model="form.counterparty_account" maxlength="60" autocomplete="off" spellcheck="false" :placeholder="t('other_items.counterparty_account_placeholder')" :aria-invalid="!!fieldErrors.counterparty_account" data-test="counterparty-account" :class="['mt-1 block font-mono', formInput, fieldErrors.counterparty_account ? 'border-danger-500' : '']" />
            <FieldNote :error="fieldErrors.counterparty_account" />
            <span v-if="!fieldErrors.counterparty_account" class="mt-1 block text-xs font-normal text-neutral-500">{{ t('other_items.counterparty_account_hint') }}</span>
          </label>
          <div v-if="docDims.enabled.value" class="sm:col-span-2" data-test="other-item-dimensions">
            <p class="mb-1 block text-sm font-medium text-neutral-700">{{ t('dimensions.header_title') }}</p>
            <DimensionFields v-model="docDims.header.value" :disabled="!docDims.canEdit.value" />
            <p v-if="docDims.hasAutoFilled.value" class="mt-1 text-xs text-neutral-500" data-test="dimension-autofilled">{{ t('dimensions.defaults.autofilled') }}</p>
          </div>
        </div>
      </section>
      <section v-if="isDoubleEntry" class="rounded-lg border border-neutral-200 bg-surface p-4 shadow-sm">
        <h2 class="mb-1 text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('other_items.accounting') }}</h2>
        <p class="mb-4 text-sm text-neutral-500">{{ t('other_items.accounting_hint') }}</p>
        <div class="grid items-start gap-4 sm:grid-cols-2">
          <label class="text-sm font-medium sm:col-span-2 sm:max-w-[calc(50%-0.5rem)]">{{ t('other_items.accounting_on') }}
            <DateInput v-model="form.accounting_on" :class="['mt-1 block', formDateInput]" data-test="editor-accounting-on" />
          </label>
          <p v-if="accountsLoading" class="text-sm text-neutral-500 sm:col-span-2" role="status">{{ t('common.loading') }}</p>
          <div v-if="accountsFailed" class="flex items-center gap-2 sm:col-span-2" role="alert">
            <FieldNote :error="t('common.error')" />
            <button type="button" class="text-sm text-primary-700 hover:underline" @click="retryAccounts">{{ t('common.retry') }}</button>
          </div>
          <label class="text-sm font-medium">{{ t('other_items.account_code') }}
            <ChartAccountSelect v-model="form.account_code" :accounts="balanceAccountChoices" :placeholder="accountPlaceholder" :disabled="accountsUnavailable" class="mt-1 block" />
            <FieldNote v-if="form.currency === 'EUR'" :hint="t('other_items.euro_account_required')" />
          </label>
          <label v-if="!splitPosting" class="text-sm font-medium">{{ t('other_items.counter_account_code') }}
            <ChartAccountSelect v-model="form.counter_account_code" :accounts="accountChoices" :placeholder="counterPlaceholder" :disabled="accountsUnavailable" class="mt-1 block" />
          </label>
        </div>
        <p v-if="vatCounterWarning" data-test="vat-counter-warning" role="status" class="mt-2 text-sm text-warning-700">
          {{ t('other_items.vat_counter_warning') }}
        </p>
        <div v-if="originSuggestion" class="mt-2 flex flex-wrap items-center gap-2 text-xs" data-test="origin-suggestion">
          <span class="text-neutral-600">{{ t('other_items.posting.suggested_for_kind', { kind: selectedKind?.name || t(`other_items.kind_by_side.${form.side}.${form.kind}`), debit: originSuggestion.debit, credit: originSuggestion.credit }) }}</span>
          <button type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" data-test="origin-suggestion-use" @click="applySuggestion">
            <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ t('other_items.posting.suggestion_use') }}
          </button>
          <button v-if="canSaveKindProfile" type="button" :disabled="savingSuggestion" :class="[btnOutlineSm('primary'), 'whitespace-nowrap']" data-test="origin-suggestion-save" @click="saveSuggestionAsDefault">
            <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.tag" /></svg>
            {{ t('other_items.posting.suggestion_save') }}
          </button>
        </div>
        <p v-if="originProfile" class="mt-2 text-xs text-neutral-500" data-test="origin-inherited">{{ t('other_items.posting.inherited_note') }}</p>
        <div v-if="splitPosting" class="mt-4">
          <OtherItemPostingLines v-model="postingLines" :accounts="accountChoices" :total="postingAmountCzk ?? 0" :accounts-unavailable="accountsUnavailable" />
          <FieldNote :error="fieldErrors.posting_lines" />
        </div>
        <button v-if="!splitPosting" type="button" :class="[btnOutline('neutral'), 'mt-4 whitespace-nowrap']" :disabled="splitRequiresRate"
          :title="splitRequiresRate ? t('other_items.posting_lines_require_rate') : undefined"
          :aria-describedby="splitRequiresRate ? splitRateHintId : undefined" @click="startSplitPosting">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
          {{ t('other_items.split_posting') }}
        </button>
        <p v-if="!splitPosting && splitRequiresRate" :id="splitRateHintId" class="mt-1 text-xs text-neutral-500">
          {{ t('other_items.posting_lines_require_rate') }}
        </p>
        <button v-else type="button" :class="[btnOutline('neutral'), 'mt-3 whitespace-nowrap']" @click="stopSplitPosting">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
          {{ t('other_items.single_posting') }}
        </button>
        <div v-if="showAccrualFields" class="mt-4 border-t border-neutral-100 pt-4" data-test="accrual-fields">
          <h3 class="text-sm font-medium">{{ t(`other_items.accrual.label_${form.side}`) }}</h3>
          <p class="mt-1 text-xs text-neutral-500">{{ t(`other_items.accrual.hint_${form.side}`) }}</p>
          <div class="mt-2 grid items-start gap-4 sm:grid-cols-2">
            <label class="text-sm font-medium">{{ t('accrual_period.from') }}
              <DateInput v-model="form.accrual_from" :aria-invalid="!!fieldErrors.accrual" :class="['mt-1 block', formDateInput, fieldErrors.accrual ? 'border-danger-500' : '']" data-test="editor-accrual-from" />
            </label>
            <label class="text-sm font-medium">{{ t('accrual_period.to') }}
              <DateInput v-model="form.accrual_to" :aria-invalid="!!fieldErrors.accrual" :class="['mt-1 block', formDateInput, fieldErrors.accrual ? 'border-danger-500' : '']" data-test="editor-accrual-to" />
            </label>
          </div>
          <AccrualSuggestionHint v-if="accrualSuggestion" :from="accrualSuggestion.from" :to="accrualSuggestion.to"
            @apply="applyAccrualSuggestion" @dismiss="accrualDismissedFor = form.title" />
          <FieldNote :error="fieldErrors.accrual" />
        </div>
      </section>
      <template v-if="canReadDocuments">
        <LinkedDocumentsPanel v-if="isEdit" entity-type="other_item" :entity-id="editId" uploadable
          :upload-folder-path="documentFolderPath" :title="t('linked_documents.title')" />
        <PendingDocumentsPanel v-else v-model="pendingDocuments" :folder-path="documentFolderPath" :title="t('linked_documents.title')" />
      </template>
      <section class="rounded-lg border border-neutral-200 bg-surface p-4 shadow-sm">
        <label class="text-sm font-medium">{{ t('other_items.note') }}
          <textarea v-model="form.note" rows="3" maxlength="2000" :class="['mt-1 block', formTextarea]" />
        </label>
      </section>
      <div class="flex flex-wrap gap-2">
        <button type="submit" :disabled="saving" :class="[btnFilled('primary'), 'whitespace-nowrap']" :title="t('other_items.save_hotkey')" data-test="editor-save">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
          {{ t(saving ? 'common.saving' : 'common.save') }}
        </button>
        <RouterLink :to="isEdit ? { name: 'other-item-detail', params: { id: editId } } : { name: 'other-items' }" :class="[btnOutline('neutral'), 'whitespace-nowrap']">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </RouterLink>
      </div>
    </form>
    <ClientFormModal v-if="partnerModalOpen"
      :defaults="{ is_vendor: form.side === 'payable', is_customer: form.side === 'receivable' }"
      @created="onPartnerCreated" @close="partnerModalOpen = false" />
  </div>
</template>
