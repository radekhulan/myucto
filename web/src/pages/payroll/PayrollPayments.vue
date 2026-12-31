<script setup lang="ts">
import TabIcon from '@/components/ui/TabIcon.vue'
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { isAxiosError } from 'axios'
import PayrollBankPaymentSubmission from '@/components/bank/PayrollBankPaymentSubmission.vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { payrollApi, type PayrollRun } from '@/api/payroll'
import {
  payrollPaymentsApi,
  type PayrollIncomingRefundLiability,
  type PayrollPayerOption,
  type PayrollPaymentAllocation,
  type PayrollPaymentBatch,
  type PayrollPaymentBatchDiscardResult,
  type PayrollPaymentBatchRescheduleResult,
  type PayrollPaymentEvidence,
  type PayrollPaymentExport,
  type PayrollPaymentExportFormat,
  type PayrollPaymentLiability,
  type PayrollPaymentLiabilityState,
  type PayrollPaymentMatch,
} from '@/api/payrollPayments'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import {
  btnFilled,
  btnFilledSm,
  btnOutline,
  btnOutlineSm,
  disabledTitle,
  BTN_DISABLED_NOTE,
  ICONS,
} from '@/components/ui/buttonStyles'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Modal from '@/components/ui/Modal.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import ColumnPicker from '@/components/ui/ColumnPicker.vue'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import { useTablePrefs, type ColumnDef } from '@/composables/useTablePrefs'
// Formátování je sdílené (useFormat) — místní kopie se lišily locale i tvarem
// data od zbytku aplikace, viz komentář u `formatMoneyMinor`.
import { formatDate, formatDateTime, formatMoneyMinor as formatMoney } from '@/composables/useFormat'
import { usePaymentTargetChange } from '@/components/payroll/usePaymentTargetChange'
import { payrollWorkingPeriod } from './payrollComponentsUi'
import PayrollPaymentDateChoice from '@/components/payroll/PayrollPaymentDateChoice.vue'
import PayrollCashPayoutDialog from '@/components/payroll/PayrollCashPayoutDialog.vue'
import PayrollPaymentBatchChangeDialog from '@/components/payroll/PayrollPaymentBatchChangeDialog.vue'
import {
  effectivePaymentDate,
  isLatePaymentDate,
  requestedPaymentDate,
  selectionDefaultPaymentDate,
  todayIso,
  type PaymentDateChoice,
} from '@/components/payroll/payrollPaymentDate'

const tabIcons = {
  liabilities: 'coin',
  batches: 'paperPlane',
  settlements: 'checkCircle',
} as const
const { t, te } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const toast = useToast()
function validPaymentPeriod(value: unknown): string | null {
  return typeof value === 'string' && /^(20|21)\d{2}-(0[1-9]|1[0-2])$/.test(value) ? value : null
}
const parsedRequestedRunId = typeof route.query.run === 'string'
  && /^[1-9]\d*$/.test(route.query.run)
  ? Number(route.query.run)
  : null
const requestedRunId = parsedRequestedRunId !== null
  && Number.isSafeInteger(parsedRequestedRunId)
  ? parsedRequestedRunId
  : null
const runShortcutRequested = route.query.focus === 'bank-order'
  && requestedRunId !== null
const runShortcutApplied = ref(false)
const runShortcutState = ref<'ready' | 'empty' | null>(null)
const period = ref(validPaymentPeriod(route.query.period) ?? payrollWorkingPeriod())
// Návrat z podpisu v bance (?bank_batch=ID) otevře dávky s vybranou dávkou.
const returnedBankBatchId = (() => {
  const raw = route.query.bank_batch
  const id = typeof raw === 'string' && /^[1-9][0-9]{0,18}$/.test(raw) ? Number(raw) : null
  return id !== null && Number.isSafeInteger(id) ? id : null
})()
const activeTab = ref<'liabilities' | 'batches' | 'settlements'>(returnedBankBatchId !== null ? 'batches' : 'liabilities')
const batchEditorOpen = ref(false)
const loading = ref(true)
/*
 * Selhalo načtení? Pak o závazcích nevíme NIC — a to je něco jiného než „za
 * tohle období žádné nejsou". Toast za pár vteřin zmizí a bez tohohle příznaku
 * by na obrazovce zůstal prázdný stav, který tvrdí, že je hotovo.
 */
const loadFailed = ref(false)
const materializing = ref(false)
/**
 * Proč příprava závazků neprošla — každý běh zvlášť.
 *
 * Příprava jede přes všechny revize, takže důvodů může být tolik, kolik je
 * běhů. Toast unese jeden a účetní pak opravuje první nález, zatímco o dalších
 * neví; panel je vypíše všechny a zůstane na obrazovce, dokud je nezavře.
 */
interface MaterializeFailure {
  key: string
  revisionNo: number | null
  liabilityKind: string | null
  reason: string
  message: string
  remediationPath: string | null
  remediationAction: string
  technicalDetail: string | null
}
const accidentInsurancePending = ref(false)
const materializeFailures = ref<MaterializeFailure[]>([])
const materializeWarnings = ref<MaterializeFailure[]>([])
const creatingBatch = ref(false)
const generatingBatchId = ref<number | null>(null)
/*
 * Z jedné dávky vzniká soubor pro banku i doklad příkazu v PDF. Bez rozlišení,
 * který z nich se právě generuje, by hláška „Generuji…" naskočila u obou
 * tlačítek naráz.
 */
const generatingFormat = ref<PayrollPaymentExportFormat | null>(null)
const downloadingExportId = ref<number | null>(null)
const hidingExportId = ref<number | null>(null)
const items = ref<PayrollPaymentLiability[]>([])
/*
 * Závazky celého období pro výběr do dávky. Tabulka stránkuje po 50, ale mzdový
 * příkaz má nést všechny platby se stejnou splatností, ne jen tu padesátku, která
 * je zrovna vidět.
 */
const selectionPool = ref<PayrollPaymentLiability[]>([])
const periodTotals = ref({ amount_minor: 0, allocated_minor: 0, settled_minor: 0 })
const runs = ref<PayrollRun[]>([])
const payerOptions = ref<PayrollPayerOption[]>([])
const batches = ref<PayrollPaymentBatch[]>([])
/*
 * Nabídky pro picker (alokace, bankovní a pokladní důkazy) chodí ze serveru
 * OŘEZANÉ. Krátký seznam přijde celý a picker pak filtruje v prohlížeči — bez
 * jediného dalšího volání. Jakmile server přizná oříznutí, přepne se ten
 * konkrétní picker do serverového hledání a řekne uživateli, že nabídka není
 * úplná; mlčky oříznutý seznam by tvrdil „nic dalšího neexistuje".
 */
const allocations = ref<PayrollPaymentAllocation[]>([])
const allocationsTruncated = ref(false)
const incomingLiabilities = ref<PayrollIncomingRefundLiability[]>([])
const incomingLiabilitiesTruncated = ref(false)
const paymentMatches = ref<PayrollPaymentMatch[]>([])
const reversibleMatchOptions = ref<PayrollPaymentMatch[]>([])
const bankEvidence = ref<PayrollPaymentEvidence[]>([])
const bankEvidenceTruncated = ref(false)
const cashEvidence = ref<PayrollPaymentEvidence[]>([])
const cashEvidenceTruncated = ref(false)
const allocationSearchResults = ref<PayrollPaymentAllocation[]>([])
const allocationSearchTruncated = ref(false)
const allocationSearching = ref(false)
const matchEvidenceSearchResults = ref<PayrollPaymentEvidence[]>([])
const matchEvidenceSearchTruncated = ref(false)
const matchEvidenceSearching = ref(false)
const reversalEvidenceSearchResults = ref<PayrollPaymentEvidence[]>([])
const reversalEvidenceSearchTruncated = ref(false)
const reversalEvidenceSearching = ref(false)
const incomingLiabilitySearchResults = ref<PayrollIncomingRefundLiability[]>([])
const incomingLiabilitySearchTruncated = ref(false)
const incomingLiabilitySearching = ref(false)
const incomingEvidenceSearchResults = ref<PayrollPaymentEvidence[]>([])
const incomingEvidenceSearchTruncated = ref(false)
const incomingEvidenceSearching = ref(false)
/*
 * Vybraná položka se drží jako CELÝ objekt, ne jen id: v serverovém režimu
 * zmizí z nabídky, jakmile uživatel napíše jiný dotaz, a bez uloženého objektu
 * by spadly limity částky i popisek vybrané položky.
 */
const pickedAllocation = ref<PayrollPaymentAllocation | null>(null)
const pickedMatchEvidence = ref<PayrollPaymentEvidence | null>(null)
const pickedReversalEvidence = ref<PayrollPaymentEvidence | null>(null)
const pickedIncomingLiability = ref<PayrollIncomingRefundLiability | null>(null)
const pickedIncomingEvidence = ref<PayrollPaymentEvidence | null>(null)
const selectedIds = ref<number[]>([])
const exportFormat = ref<'abo' | 'sepa' | 'manual' | null>(null)
const payerReference = ref<string | null>(null)
const selectedAllocationId = ref<number | null>(null)
const selectedMatchEvidence = ref<string | null>(null)
const matchAmount = ref('')
const matching = ref(false)
const selectedSourceMatchId = ref<number | null>(null)
const selectedReversalEvidence = ref<string | null>(null)
const reversalAmount = ref('')
const reversing = ref(false)
const selectedIncomingLiabilityId = ref<number | null>(null)
const incomingEvidenceKind = ref<'bank' | 'cash'>('bank')
const selectedIncomingEvidence = ref<string | null>(null)
const incomingAmount = ref('')
const incomingConfirmed = ref(false)
const matchingIncoming = ref(false)
let loadSequence = 0
const pendingExportKeys = new Map<string, string>()
const pendingReconciliationKeys = new Map<string, string>()

const COLUMNS: ColumnDef[] = [
  { key: 'recipient', labelKey: 'payroll.payments.recipient_label', required: true },
  { key: 'kind', labelKey: 'payroll.payments.kind_label' },
  { key: 'destination', labelKey: 'payroll.payments.destination' },
  { key: 'due_on', labelKey: 'payroll.payments.due_on' },
  { key: 'amount', labelKey: 'payroll.payments.amount', required: true },
  { key: 'settled', labelKey: 'payroll.payments.settled' },
  { key: 'status', labelKey: 'payroll.payments.status' },
]
const tbl = useTablePrefs('payroll-payments', COLUMNS)

const pageSize = 50
// Strop stránky API závazků (PayrollPaymentQueryService::LIST_MAX_LIMIT).
const POOL_PAGE_SIZE = 200
const total = ref(0)
const offset = ref(0)
const currentPage = computed(() => Math.floor(offset.value / pageSize) + 1)

function goToPage(nextPage: number): void {
  offset.value = Math.max(0, (nextPage - 1) * pageSize)
  void load()
}

// Historie párování má vlastní stránkování — je to jiný seznam než závazky
// a přepnutí strany v jednom nesmí přehazovat druhý.
const matchPageSize = 25
const matchTotal = ref(0)
const matchOffset = ref(0)
const matchPage = computed(() => Math.floor(matchOffset.value / matchPageSize) + 1)

function goToMatchPage(nextPage: number): void {
  matchOffset.value = Math.max(0, (nextPage - 1) * matchPageSize)
  void load()
}

/** Změna období mění obsah seznamu, takže stránka musí zpět na začátek. */
function reload(): void {
  offset.value = 0
  matchOffset.value = 0
  void load()
}

function changePeriod(): void {
  void router.replace({ query: { ...route.query, period: period.value, remember: undefined } })
  reload()
}

watch(() => route.query.period, value => {
  const next = validPaymentPeriod(value) ?? payrollWorkingPeriod()
  if (next === period.value) return
  period.value = next
  reload()
})

const materializableRevisions = computed(() => {
  const seen = new Set<number>()
  return runs.value.filter(run => {
    if (run.revision_id === null || seen.has(run.revision_id)) return false
    if (!['approved', 'posted', 'payment_ready', 'paid', 'closed'].includes(run.status)) return false
    if (!run.payment_materialization_supported) return false
    seen.add(run.revision_id)
    return true
  })
})
const canMaterialize = computed(() =>
  auth.canWrite('payroll.payments') && materializableRevisions.value.length > 0,
)
/*
 * Proč je „Připravit závazky" zašedlé. Vrací `null`, když akce jde spustit —
 * tlačítko pak žádnou omluvu nepotřebuje. Po selhání načtení je odpověď jiná:
 * o revizích nic nevíme, takže neříkáme „schvalte revizi" (třeba už schválená
 * je), ale pravdu — data chybí.
 */
const materializeBlockedReason = computed<string | null>(() => {
  if (canMaterialize.value) return null
  if (loadFailed.value) return t('payroll.payments.materialize_blocked_unknown')
  return t('payroll.payments.materialize_blocked')
})
/*
 * Součty za celé období počítá server. Sečíst je z `items` by po zavedení
 * stránkování znamenalo hlásit jako „celkem" jen tolik, kolik se zrovna vešlo
 * na obrazovku. Znaménko příchozích závazků má server vyřešené stejně jako
 * `signed()`.
 */
const totals = computed(() => ({
  amount: periodTotals.value.amount_minor,
  allocated: periodTotals.value.allocated_minor,
  settled: periodTotals.value.settled_minor,
}))
const selectedItems = computed(() => {
  const ids = new Set(selectedIds.value)
  const known = new Map(selectionPool.value.map(item => [item.id, item]))
  for (const item of items.value) known.set(item.id, item)
  return [...known.values()].filter(item => ids.has(item.id))
})
const selectionAnchor = computed(() => selectedItems.value[0] ?? null)
const selectedTotalMinor = computed(() => selectedItems.value.reduce(
  (sum, item) => sum + remainingMinor(item),
  0,
))
const paymentSelectionSummary = computed(() => t('payroll.payments.batch.selection_summary', {
  count: selectedItems.value.length,
  amount: formatMoney(selectedTotalMinor.value, selectionAnchor.value?.currency_code || 'CZK'),
}))
const payerSelectOptions = computed(() => {
  const anchor = selectionAnchor.value
  if (!anchor) return []
  if (anchor.recipient_kind === 'cash') {
    return [{
      value: 'cash',
      label: t('payroll.payments.batch.cash_payer'),
      secondary: t('payroll.payments.recipient.cash'),
    }]
  }
  return payerOptions.value
    .filter(option =>
      option.currency_code === anchor.currency_code
      && exportFormat.value !== null
      && exportFormat.value !== 'manual'
      && option.export_formats.includes(exportFormat.value),
    )
    .map(option => ({
      value: option.reference,
      label: [option.bank_name, option.masked_account].filter(Boolean).join(' · '),
      secondary: option.currency_code,
    }))
})
const formatSelectOptions = computed(() => {
  const anchor = selectionAnchor.value
  if (!anchor) return []
  if (anchor.recipient_kind === 'cash') {
    return [{
      value: 'manual' as const,
      label: t('payroll.payments.batch.format.manual'),
    }]
  }
  if (anchor.currency_code === 'CZK') {
    return [{
      value: 'abo' as const,
      label: t('payroll.payments.batch.format.abo'),
    }]
  }
  if (anchor.currency_code === 'EUR') {
    return [{
      value: 'sepa' as const,
      label: t('payroll.payments.batch.format.sepa'),
    }]
  }
  return []
})
/*
 * Datum úhrady nové dávky. Výchozí „podle splatnosti" se serveru neposílá,
 * takže dávka vznikne přesně jako dřív. Zvolený režim (např. „Dnes") zůstává
 * i pro další dávku - účetní, která platí vše hned, ho nastaví jednou pro
 * mzdy i pro všechny skupiny odvodů. Potvrzení pozdní platby se ale u každé
 * dávky zadává znovu.
 */
const today = todayIso()
const paymentDateChoice = ref<PaymentDateChoice>({ mode: 'statutory', customDate: '' })
const latePaymentConfirmed = ref(false)
const selectionDefaultDate = computed(() => selectionDefaultPaymentDate(selectedItems.value))
const selectionPaymentDate = computed(() => effectivePaymentDate(
  paymentDateChoice.value,
  selectionDefaultDate.value,
  today,
))
const selectionPaymentLate = computed(() => isLatePaymentDate(
  selectionPaymentDate.value,
  selectionDefaultDate.value,
))
const paymentDateReady = computed(() => {
  const requested = requestedPaymentDate(paymentDateChoice.value, today)
  if (paymentDateChoice.value.mode === 'custom' && requested === null) return false
  if (requested !== null && requested < today) return false
  return !selectionPaymentLate.value || latePaymentConfirmed.value
})
watch(selectionDefaultDate, () => { latePaymentConfirmed.value = false })
const canCreateBatch = computed(() =>
  auth.canWrite('payroll.payments')
  && selectedItems.value.length > 0
  && exportFormat.value !== null
  && payerReference.value !== null
  && paymentDateReady.value,
)
const allocationPool = computed(() => {
  const pool = new Map<number, PayrollPaymentAllocation>()
  for (const item of allocations.value) pool.set(item.id, item)
  for (const item of allocationSearchResults.value) pool.set(item.id, item)
  if (pickedAllocation.value) pool.set(pickedAllocation.value.id, pickedAllocation.value)
  return pool
})
const selectedAllocation = computed(() =>
  allocationPool.value.get(selectedAllocationId.value ?? -1) ?? null,
)
const incomingLiabilityPool = computed(() => {
  const pool = new Map<number, PayrollIncomingRefundLiability>()
  for (const item of incomingLiabilities.value) pool.set(item.id, item)
  for (const item of incomingLiabilitySearchResults.value) pool.set(item.id, item)
  if (pickedIncomingLiability.value) {
    pool.set(pickedIncomingLiability.value.id, pickedIncomingLiability.value)
  }
  return pool
})
const selectedIncomingLiability = computed(() =>
  incomingLiabilityPool.value.get(selectedIncomingLiabilityId.value ?? -1) ?? null,
)
// Nabídka storna se bere ze serverem vrácené množiny vratných událostí, ne
// ze zobrazené stránky historie — jinak by šlo stornovat jen to, co má
// uživatel zrovna na obrazovce.
const reversibleMatches = computed(() => reversibleMatchOptions.value.filter(
  item => item.event_kind === 'matched' && item.reversible_minor > 0,
))
const selectedSourceMatch = computed(() =>
  reversibleMatches.value.find(item => item.id === selectedSourceMatchId.value)
  ?? null,
)
// Zúžení nabídky důkazů podle měny, směru a použitelnosti je STEJNÉ pravidlo
// jako v serverovém hledání (`usage`). Tady se uplatní na lokální seznam,
// tam v dotazu — jinak by ze serverem vybrané dvacítky po klientském filtru
// zbylo prázdno, které vypadá jako „žádný důkaz neexistuje".
function matchEvidenceMatches(
  item: PayrollPaymentEvidence,
  allocation: PayrollPaymentAllocation,
): boolean {
  return item.currency_code === allocation.currency_code
    && item.direction === allocation.direction
    && item.available_match_minor > 0
    && (item.kind !== 'cash' || item.status === 'posted')
}
const matchEvidenceRemote = computed(() => selectedAllocation.value?.channel === 'bank'
  ? bankEvidenceTruncated.value
  : cashEvidenceTruncated.value)
const matchEvidenceCandidates = computed(() => {
  const allocation = selectedAllocation.value
  if (!allocation) return []
  if (matchEvidenceRemote.value) return matchEvidenceSearchResults.value
  const evidence = allocation.channel === 'bank'
    ? bankEvidence.value
    : cashEvidence.value
  return evidence.filter(item => matchEvidenceMatches(item, allocation))
})
const reversalEvidenceRemote = computed(() =>
  selectedSourceMatch.value?.evidence_kind === 'cash'
    ? cashEvidenceTruncated.value
    : bankEvidenceTruncated.value)
const reversalEvidenceCandidates = computed(() => {
  const match = selectedSourceMatch.value
  if (!match) return []
  if (reversalEvidenceRemote.value) return reversalEvidenceSearchResults.value
  const direction = match.allocation_direction === 'outgoing'
    ? 'incoming'
    : 'outgoing'
  const evidence = match.evidence_kind === 'cash' ? cashEvidence.value : bankEvidence.value
  return evidence.filter(item =>
    item.available_reversal_minor > 0
    && item.currency_code === match.allocation_currency_code
    && (item.cash_document_id === match.cash_document_id && item.status === 'reversed'
      || item.direction === direction && (item.kind === 'bank' || item.status === 'posted')),
  )
})
const incomingEvidenceRemote = computed(() => incomingEvidenceKind.value === 'bank'
  ? bankEvidenceTruncated.value
  : cashEvidenceTruncated.value)
const incomingEvidenceCandidates = computed(() => {
  const liability = selectedIncomingLiability.value
  if (!liability) return []
  if (incomingEvidenceRemote.value) return incomingEvidenceSearchResults.value
  const evidence = incomingEvidenceKind.value === 'bank'
    ? bankEvidence.value
    : cashEvidence.value
  return evidence.filter(item =>
    item.kind === incomingEvidenceKind.value
    && item.currency_code === liability.currency_code
    && item.direction === 'incoming'
    && item.available_match_minor > 0
    && (item.kind !== 'cash' || item.status === 'posted'),
  )
})
const allocationOptionSource = computed(() => allocationsTruncated.value
  ? allocationSearchResults.value
  : allocations.value)
const allocationSelectOptions = computed(() => allocationOptionSource.value
  .map(item => ({
    value: item.id,
    label: recipientName(item),
    secondary: `${kindLabel(item.liability_kind)} · ${formatMoney(
      item.remaining_minor,
      item.currency_code,
    )}`,
  })))
const matchEvidenceSelectOptions = computed(() =>
  matchEvidenceCandidates.value.map(evidenceOption),
)
const sourceMatchSelectOptions = computed(() => reversibleMatches.value.map(
  item => ({
    value: item.id,
    label: recipientName(item),
    secondary: `${formatDate(item.actual_payment_date)} · ${formatMoney(
      item.reversible_minor,
      item.evidence_currency_code,
    )}`,
  }),
))
const reversalEvidenceSelectOptions = computed(() =>
  reversalEvidenceCandidates.value.map(evidenceOption),
)
function incomingLiabilityOption(item: PayrollIncomingRefundLiability) {
  return {
    value: item.id,
    label: recipientName(item),
    secondary: `${kindLabel(item.liability_kind)} · ${formatMoney(
      item.remaining_minor,
      item.currency_code,
    )}`,
  }
}
const incomingLiabilityOptionSource = computed(() =>
  incomingLiabilitiesTruncated.value
    ? incomingLiabilitySearchResults.value
    : incomingLiabilities.value,
)
const incomingLiabilitySelectOptions = computed(() =>
  incomingLiabilityOptionSource.value.map(incomingLiabilityOption),
)
const selectedIncomingLiabilityOption = computed(() =>
  selectedIncomingLiability.value
    ? incomingLiabilityOption(selectedIncomingLiability.value)
    : null,
)
const incomingEvidenceSelectOptions = computed(() =>
  incomingEvidenceCandidates.value.map(evidenceOption),
)
// Vybraný důkaz se hledá v nabídce, a když v ní není (server ji mezitím zúžil
// jiným dotazem), použije se zapamatovaný objekt. Bez toho by po přepsání
// hledání spadl limit částky na nulu a tlačítko by zšedlo bez důvodu.
const selectedMatchEvidenceItem = computed(() =>
  matchEvidenceCandidates.value.find(
    item => evidenceKey(item) === selectedMatchEvidence.value,
  )
  ?? (pickedMatchEvidence.value
    && evidenceKey(pickedMatchEvidence.value) === selectedMatchEvidence.value
    ? pickedMatchEvidence.value
    : null),
)
const selectedReversalEvidenceItem = computed(() =>
  reversalEvidenceCandidates.value.find(
    item => evidenceKey(item) === selectedReversalEvidence.value,
  )
  ?? (pickedReversalEvidence.value
    && evidenceKey(pickedReversalEvidence.value) === selectedReversalEvidence.value
    ? pickedReversalEvidence.value
    : null),
)
const selectedIncomingEvidenceItem = computed(() =>
  incomingEvidenceCandidates.value.find(
    item => evidenceKey(item) === selectedIncomingEvidence.value,
  )
  ?? (pickedIncomingEvidence.value
    && evidenceKey(pickedIncomingEvidence.value) === selectedIncomingEvidence.value
    ? pickedIncomingEvidence.value
    : null),
)
const selectedIncomingEvidenceOption = computed(() =>
  selectedIncomingEvidenceItem.value
    ? evidenceOption(selectedIncomingEvidenceItem.value)
    : null,
)
const matchLimitMinor = computed(() => Math.min(
  selectedAllocation.value?.remaining_minor ?? 0,
  selectedMatchEvidenceItem.value?.available_match_minor ?? 0,
))
const reversalLimitMinor = computed(() => Math.min(
  selectedSourceMatch.value?.reversible_minor ?? 0,
  selectedReversalEvidenceItem.value?.available_reversal_minor ?? 0,
))
const incomingLimitMinor = computed(() => Math.min(
  selectedIncomingLiability.value?.remaining_minor ?? 0,
  selectedIncomingEvidenceItem.value?.available_match_minor ?? 0,
))
const canMatch = computed(() =>
  auth.canWrite('payroll.payments')
  && selectedAllocation.value !== null
  && selectedMatchEvidenceItem.value !== null
  && parseMinor(matchAmount.value) > 0
  && parseMinor(matchAmount.value) <= matchLimitMinor.value,
)
const canReverse = computed(() =>
  auth.canWrite('payroll.payments')
  && selectedSourceMatch.value !== null
  && selectedReversalEvidenceItem.value !== null
  && parseMinor(reversalAmount.value) > 0
  && parseMinor(reversalAmount.value) <= reversalLimitMinor.value,
)
const canMatchIncoming = computed(() =>
  auth.canWrite('payroll.payments')
  && incomingConfirmed.value
  && selectedIncomingLiability.value !== null
  && selectedIncomingEvidenceItem.value !== null
  && parseMinor(incomingAmount.value) > 0
  && parseMinor(incomingAmount.value) <= incomingLimitMinor.value,
)

function signed(item: PayrollPaymentLiability, amount: number): number {
  return item.direction === 'incoming' ? -amount : amount
}

function remainingMinor(item: PayrollPaymentLiability): number {
  return Math.max(0, item.amount_minor - item.allocated_minor)
}

function isSelectable(item: PayrollPaymentLiability): boolean {
  if (!isOpenBatchable(item)) return false
  const anchor = selectionAnchor.value
  return !anchor
    || anchor.id === item.id
    || isSameBatchGroup(anchor, item)
}

/**
 * Proč zrovna tenhle závazek nejde zaškrtnout.
 *
 * Zakázané zaškrtávátko bez vysvětlení vypadá jako porucha. Nejčastěji je
 * závazek už v jiné dávce, případně se nehodí k té rozdělané: do jedné dávky
 * patří jen platby se stejným dnem splatnosti, měnou a plátcem.
 */
function selectionBlockedReason(item: PayrollPaymentLiability): string | null {
  if (isSelected(item.id) || isSelectable(item)) return null
  if (item.batch_eligibility !== 'ready') {
    return t('payroll.payments.batch.select_blocked_not_ready')
  }
  if (!['open', 'partially_batched'].includes(item.state)
    || remainingMinor(item) <= 0
  ) {
    return t(item.settled_minor >= item.amount_minor
      ? 'payroll.payments.batch.select_blocked_paid'
      : 'payroll.payments.batch.select_blocked_batched')
  }

  return t('payroll.payments.batch.select_blocked_group')
}

/**
 * Má vůbec smysl ukazovat sloupec s výběrem?
 *
 * Když je celé období zařazené do dávek, nešlo by zaškrtnout ani jedno pole
 * a účetní kouká na sloupec šedivých zaškrtávátek bez důvodu. Sloupec se
 * proto schová celý včetně hlavičky a místo něj se pod tabulkou objeví věta,
 * proč vybírat není co - to je poctivější než zakázané ovládání.
 *
 * Řídí se tím, co je zaškrtnutelné TEĎ: jakmile přibude nezařazený závazek
 * (další běh, oprava, částečná úhrada), sloupec se vrátí sám.
 */
const hasSelectableItems = computed(
  () => items.value.some(item => isSelected(item.id) || isSelectable(item))
    // Nezařazené platby mohou ležet na jiné straně; „vybrat vše“ je posbírá ze všech.
    || (total.value > items.value.length
      && periodTotals.value.amount_minor > periodTotals.value.allocated_minor),
)

/** Proč není co vybírat - stejné důvody jako u jednotlivého řádku. */
const nothingToSelectReason = computed<string | null>(() => {
  if (hasSelectableItems.value || items.value.length === 0) return null
  const reasons = new Set(
    items.value
      .map(item => selectionBlockedReason(item))
      .filter((reason): reason is string => reason !== null),
  )

  if (reasons.size === 1) return [...reasons][0]
  return items.value.some(item => item.batch_eligibility !== 'ready' && remainingMinor(item) > 0)
    ? t('payroll.payments.batch.select_blocked_rest')
    : t('payroll.payments.batch.select_blocked_all')
})

function isOpenBatchable(item: PayrollPaymentLiability): boolean {
  return !(
    item.batch_eligibility !== 'ready'
    || !['open', 'partially_batched'].includes(item.state)
    || remainingMinor(item) <= 0
  )
}

function isSameBatchGroup(
  anchor: PayrollPaymentLiability,
  item: PayrollPaymentLiability,
): boolean {
  return anchor.due_on === item.due_on
    && anchor.currency_code === item.currency_code
    && anchor.recipient_kind === item.recipient_kind
}

function toggleSelection(item: PayrollPaymentLiability): void {
  if (!isSelectable(item) && !selectedIds.value.includes(item.id)) return
  selectedIds.value = selectedIds.value.includes(item.id)
    ? selectedIds.value.filter(id => id !== item.id)
    : [...selectedIds.value, item.id]
}

/** Všechny závazky období, po stránkách v rozsahu, který API dovolí. */
async function periodLiabilities(requestedPeriod: string): Promise<PayrollPaymentLiability[]> {
  const all: PayrollPaymentLiability[] = []
  for (let pageOffset = 0; ; pageOffset += POOL_PAGE_SIZE) {
    const page = await payrollPaymentsApi.liabilities(requestedPeriod, { limit: POOL_PAGE_SIZE, offset: pageOffset })
    all.push(...page.items)
    if (page.items.length < POOL_PAGE_SIZE || all.length >= page.total) return all
  }
}

/** Server přijme do jedné dávky nejvýše 500 závazků; zbytek skupiny zůstane na další. */
const BATCH_MAX_ITEMS = 500

function limitedBatchSelection(group: PayrollPaymentLiability[]): number[] {
  if (group.length > BATCH_MAX_ITEMS) {
    toast.info(t('payroll.payments.batch.selection_limited', { max: BATCH_MAX_ITEMS, total: group.length }))
  }
  return group.slice(0, BATCH_MAX_ITEMS).map(item => item.id)
}

/** Zaškrtne všechny závazky období, které se hodí do jedné dávky s prvním z nich. */
async function toggleAll(): Promise<void> {
  if (selectedIds.value.length > 0) {
    selectedIds.value = []
    return
  }
  const requestedPeriod = period.value
  const pool = await periodLiabilities(requestedPeriod)
  if (requestedPeriod !== period.value) return
  selectionPool.value = pool
  const first = items.value.find(item => isOpenBatchable(item)) ?? pool.find(item => isOpenBatchable(item))
  if (!first) return
  selectedIds.value = limitedBatchSelection(pool
    .filter(item => isOpenBatchable(item) && (item.id === first.id || isSameBatchGroup(first, item))))
}

function isSelected(id: number): boolean {
  return selectedIds.value.includes(id)
}

function formatFileSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`
  return `${new Intl.NumberFormat(undefined, {
    maximumFractionDigits: 1,
  }).format(bytes / 1024)} kB`
}

function evidenceKey(evidence: PayrollPaymentEvidence): string {
  return evidence.kind === 'bank'
    ? `bank:${evidence.bank_statement_id}:${evidence.bank_transaction_id}`
    : `cash:${evidence.cash_document_id}`
}

function evidenceOption(evidence: PayrollPaymentEvidence) {
  return {
    value: evidenceKey(evidence),
    label: `${formatDate(evidence.date)} · ${formatMoney(
      evidence.amount_minor,
      evidence.currency_code,
    )}`,
    secondary: evidence.description
      || evidence.reference
      || t(`payroll.payments.recipient.${evidence.kind}`),
  }
}

/**
 * Serverové hledání v nabídce pickeru.
 *
 * Volá se jen tehdy, když server nabídku oříznul. Krátký seznam zůstává
 * kompletní v prohlížeči, takže výběr v něm nestojí ani jeden dotaz navíc.
 */
async function searchAllocationOptions(query: string): Promise<void> {
  if (!allocationsTruncated.value) return
  allocationSearching.value = true
  try {
    const result = await payrollPaymentsApi.searchOptions({
      period: period.value,
      kind: 'allocations',
      q: query,
    })
    allocationSearchResults.value = result.items as PayrollPaymentAllocation[]
    allocationSearchTruncated.value = result.truncated
  } catch (error) {
    allocationSearchResults.value = []
    allocationSearchTruncated.value = false
    toast.error(apiErrorMessage(error, t('payroll.payments.options_failed')))
  } finally {
    allocationSearching.value = false
  }
}

async function searchMatchEvidenceOptions(query: string): Promise<void> {
  const allocation = selectedAllocation.value
  if (!allocation || !matchEvidenceRemote.value) return
  matchEvidenceSearching.value = true
  try {
    const result = await payrollPaymentsApi.searchOptions({
      period: period.value,
      kind: allocation.channel === 'bank' ? 'bank_evidence' : 'cash_evidence',
      q: query,
      currency: allocation.currency_code,
      direction: allocation.direction,
      usage: 'match',
    })
    matchEvidenceSearchResults.value = result.items as PayrollPaymentEvidence[]
    matchEvidenceSearchTruncated.value = result.truncated
  } catch (error) {
    matchEvidenceSearchResults.value = []
    matchEvidenceSearchTruncated.value = false
    toast.error(apiErrorMessage(error, t('payroll.payments.options_failed')))
  } finally {
    matchEvidenceSearching.value = false
  }
}

async function searchReversalEvidenceOptions(query: string): Promise<void> {
  const match = selectedSourceMatch.value
  if (!match || !reversalEvidenceRemote.value) return
  reversalEvidenceSearching.value = true
  try {
    const result = await payrollPaymentsApi.searchOptions({
      period: period.value,
      kind: match.evidence_kind === 'cash' ? 'cash_evidence' : 'bank_evidence',
      q: query,
      usage: 'reversal',
      source_cash_document_id: match.cash_document_id ?? undefined,
      currency: match.allocation_currency_code,
      direction: match.allocation_direction === 'outgoing' ? 'incoming' : 'outgoing',
    })
    reversalEvidenceSearchResults.value = result.items as PayrollPaymentEvidence[]
    reversalEvidenceSearchTruncated.value = result.truncated
  } catch (error) {
    reversalEvidenceSearchResults.value = []
    reversalEvidenceSearchTruncated.value = false
    toast.error(apiErrorMessage(error, t('payroll.payments.options_failed')))
  } finally {
    reversalEvidenceSearching.value = false
  }
}

async function searchIncomingLiabilityOptions(query: string): Promise<void> {
  if (!incomingLiabilitiesTruncated.value) return
  incomingLiabilitySearching.value = true
  try {
    const result = await payrollPaymentsApi.searchOptions({
      period: period.value,
      kind: 'incoming_liabilities',
      q: query,
    })
    incomingLiabilitySearchResults.value =
      result.items as PayrollIncomingRefundLiability[]
    incomingLiabilitySearchTruncated.value = result.truncated
  } catch (error) {
    incomingLiabilitySearchResults.value = []
    incomingLiabilitySearchTruncated.value = false
    toast.error(apiErrorMessage(error, t('payroll.payments.options_failed')))
  } finally {
    incomingLiabilitySearching.value = false
  }
}

async function searchIncomingEvidenceOptions(query: string): Promise<void> {
  const liability = selectedIncomingLiability.value
  if (!liability || !incomingEvidenceRemote.value) return
  incomingEvidenceSearching.value = true
  try {
    const result = await payrollPaymentsApi.searchOptions({
      period: period.value,
      kind: incomingEvidenceKind.value === 'bank'
        ? 'bank_evidence'
        : 'cash_evidence',
      q: query,
      currency: liability.currency_code,
      direction: 'incoming',
      usage: 'match',
    })
    incomingEvidenceSearchResults.value = result.items as PayrollPaymentEvidence[]
    incomingEvidenceSearchTruncated.value = result.truncated
  } catch (error) {
    incomingEvidenceSearchResults.value = []
    incomingEvidenceSearchTruncated.value = false
    toast.error(apiErrorMessage(error, t('payroll.payments.options_failed')))
  } finally {
    incomingEvidenceSearching.value = false
  }
}

function parseMinor(value: string): number {
  const normalized = value.trim().replace(/\s+/g, '').replace(',', '.')
  const match = normalized.match(/^(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?$/)
  if (!match) return 0
  const whole = Number(match[1])
  const fraction = Number((match[2] || '').padEnd(2, '0'))
  if (!Number.isSafeInteger(whole) || !Number.isSafeInteger(fraction)) return 0
  const minor = (whole * 100) + fraction
  return Number.isSafeInteger(minor) ? minor : 0
}

function minorInput(amountMinor: number): string {
  const whole = Math.floor(amountMinor / 100)
  const fraction = String(amountMinor % 100).padStart(2, '0')
  return `${whole},${fraction}`
}

function evidencePayload(evidence: PayrollPaymentEvidence) {
  if (evidence.kind === 'bank') {
    return {
      kind: 'bank' as const,
      bank_statement_id: evidence.bank_statement_id!,
      bank_transaction_id: evidence.bank_transaction_id!,
    }
  }
  return {
    kind: 'cash' as const,
    cash_document_id: evidence.cash_document_id!,
  }
}

function reconciliationKey(scope: string): string {
  const existing = pendingReconciliationKeys.get(scope)
  if (existing) return existing
  const random = globalThis.crypto?.randomUUID?.()
    ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`
  const key = `payroll-${scope}-${random}`
  pendingReconciliationKeys.set(scope, key)
  return key
}

function kindLabel(kind: string): string {
  const key = `payroll.payments.kind.${kind}`
  return kind !== '' && te(key)
    ? t(key)
    : t('payroll.payments.preparation.unknown_kind')
}

/**
 * Stav protizápisu v deníku (Ú-16). `null` NENÍ chyba: spárování je starší než
 * tahle funkce, takže se o zaúčtování nikdy nepokusilo. Kdyby se to slilo se
 * `skipped`, účetní by u historických plateb hledala vadu, která neexistuje.
 */
function postingLabel(status: PayrollPaymentMatch['posting_status']): string {
  return t(`payroll.payments.settlements.posting.${status ?? 'not_attempted'}`)
}

function postingChipClass(status: PayrollPaymentMatch['posting_status']): string {
  if (status === 'posted') return 'bg-success-50 text-success-700'
  if (status === 'skipped') return 'bg-warning-50 text-warning-700'
  return 'bg-neutral-100 text-neutral-600'
}

function postingReasonLabel(reason: string): string {
  const key = `payroll.payments.settlements.posting_reason.${reason}`
  const translated = t(key)
  return translated === key ? t('payroll.payments.preparation.unknown_posting_reason') : translated
}

function postingReasonUnknown(reason: string): boolean {
  const key = `payroll.payments.settlements.posting_reason.${reason}`
  return t(key) === key
}

function recipientName(item: { recipient_name?: string | null, employee_name: string | null }): string {
  return item.recipient_name
    || item.employee_name
    || t('payroll.payments.company')
}

function stateLabel(state: PayrollPaymentLiabilityState): string {
  return t(`payroll.payments.state.${state}`)
}

function stateClass(state: PayrollPaymentLiabilityState): string {
  if (state === 'settled') return 'bg-success-50 text-success-700'
  if (state === 'partially_settled') return 'bg-warning-50 text-warning-700'
  if (state === 'batched' || state === 'partially_batched') {
    return 'bg-payroll-50 text-payroll-700'
  }
  return 'bg-neutral-100 text-neutral-700'
}

async function load(): Promise<void> {
  const sequence = ++loadSequence
  const requestedPeriod = period.value
  loading.value = true
  loadFailed.value = false
  try {
    const [
      liabilityList,
      runList,
      payerList,
      batchList,
      reconciliation,
    ] = await Promise.all([
      payrollPaymentsApi.liabilities(requestedPeriod, { limit: pageSize, offset: offset.value }),
      payrollApi.runs(requestedPeriod),
      payrollPaymentsApi.payerOptions(),
      payrollPaymentsApi.batches(requestedPeriod),
      payrollPaymentsApi.reconciliation(requestedPeriod, {
        limit: matchPageSize,
        offset: matchOffset.value,
      }),
    ])
    if (sequence === loadSequence && requestedPeriod === period.value) {
      items.value = liabilityList.items
      total.value = liabilityList.total
      periodTotals.value = liabilityList.totals
      accidentInsurancePending.value = liabilityList.accident_insurance_pending === true
      runs.value = runList
      payerOptions.value = payerList
      batches.value = batchList.items
      allocations.value = reconciliation.allocations
      allocationsTruncated.value = reconciliation.allocations_truncated
      incomingLiabilities.value = reconciliation.incoming_liabilities
      incomingLiabilitiesTruncated.value =
        reconciliation.incoming_liabilities_truncated
      paymentMatches.value = reconciliation.matches
      matchTotal.value = reconciliation.matches_total
      reversibleMatchOptions.value = reconciliation.reversible_matches
      bankEvidence.value = reconciliation.bank_evidence
      bankEvidenceTruncated.value = reconciliation.bank_evidence_truncated
      cashEvidence.value = reconciliation.cash_evidence
      cashEvidenceTruncated.value = reconciliation.cash_evidence_truncated
      allocationSearchResults.value = []
      allocationSearchTruncated.value = false
      matchEvidenceSearchResults.value = []
      matchEvidenceSearchTruncated.value = false
      reversalEvidenceSearchResults.value = []
      reversalEvidenceSearchTruncated.value = false
      incomingLiabilitySearchResults.value = []
      incomingLiabilitySearchTruncated.value = false
      incomingEvidenceSearchResults.value = []
      incomingEvidenceSearchTruncated.value = false
      // Výběr se ruší jen tehdy, když nabídka NENÍ oříznutá. U oříznuté je
      // „není v poslané nabídce" bezcenná informace: alokace může existovat
      // a jen se do stropu nevešla.
      if (!reconciliation.allocations_truncated
        && !reconciliation.allocations.some(
          item => item.id === selectedAllocationId.value,
        )
      ) {
        selectedAllocationId.value = null
        pickedAllocation.value = null
      }
      if (!reconciliation.reversible_matches.some(
        item => item.id === selectedSourceMatchId.value,
      )) {
        selectedSourceMatchId.value = null
      }
      if (!reconciliation.incoming_liabilities_truncated
        && !reconciliation.incoming_liabilities.some(
          item => item.id === selectedIncomingLiabilityId.value,
        )
      ) {
        selectedIncomingLiabilityId.value = null
        pickedIncomingLiability.value = null
      }
      const crossPage = selectedIds.value.some(id => !liabilityList.items.some(item => item.id === id))
      if ((runShortcutRequested && !runShortcutApplied.value) || crossPage) {
        const pool = await periodLiabilities(requestedPeriod)
        if (sequence !== loadSequence || requestedPeriod !== period.value) return
        selectionPool.value = pool
      } else {
        selectionPool.value = []
      }
      selectedIds.value = selectedIds.value.filter(id =>
        [...liabilityList.items, ...selectionPool.value].some(item => item.id === id && isOpenBatchable(item)),
      )
      if (runShortcutRequested && !runShortcutApplied.value) {
        const candidates = selectionPool.value.filter(item =>
          item.run_id === requestedRunId && isOpenBatchable(item),
        )
        const anchor = candidates[0]
        selectedIds.value = anchor
          ? limitedBatchSelection(candidates.filter(item => isSameBatchGroup(anchor, item)))
          : []
        runShortcutState.value = selectedIds.value.length > 0
          ? 'ready'
          : 'empty'
        runShortcutApplied.value = true
        if (activeTab.value === 'liabilities' && runShortcutState.value === 'ready') batchEditorOpen.value = true
      }
    }
  } catch (error) {
    if (sequence === loadSequence) {
      /*
       * Kolekce se schválně NEVYNULUJÍ. Prázdné pole se v šabloně nedá odlišit
       * od „období nemá žádné závazky", takže by stránka po výpadku sítě
       * sebejistě tvrdila nepravdu. Poslední úspěšně načtená data jsou pořád
       * lepší informace než prázdno; nad nimi se vykreslí `loadFailed` stav
       * s nabídkou opakování. Výběr se ale ruší — potvrzovat dávku nad daty,
       * o kterých nevíme, jestli pořád platí, je past.
       */
      selectedIds.value = []
      loadFailed.value = true
      toast.error(apiErrorMessage(error, t('payroll.payments.load_failed')))
    }
  } finally {
    if (sequence === loadSequence) loading.value = false
  }
}

/*
 * „Zaplatil jsem" — záchranná brzda pro odvod zaplacený mimo aplikaci.
 * Úmyslně NEMĚNÍ saldo: závazek zůstane otevřený, dokud ho neuzavře skutečný
 * bankovní pohyb. Zhasne jen termín v hlídači, ať účetní nestraší něco, co je
 * dávno zaplacené (backend: PayrollPaymentSettlementDeclarationService).
 */
const declaringLiabilityId = ref<number | null>(null)
const recognizing = ref(false)

function canDeclareSettlement(item: PayrollPaymentLiability): boolean {
  return auth.canWrite('payroll.payments')
    && item.direction === 'outgoing'
    && item.settlement_signal === null
    && item.state !== 'settled'
}

async function declareSettlement(item: PayrollPaymentLiability): Promise<void> {
  if (!canDeclareSettlement(item) || declaringLiabilityId.value !== null) return
  declaringLiabilityId.value = item.id
  try {
    await payrollPaymentsApi.declareSettlement(item.id, {})
    toast.success(t('payroll.payments.settlement_signal.declared'))
    await load()
  } catch (error) {
    toast.error(apiErrorMessage(error, t('payroll.payments.settlement_signal.declare_failed')))
  } finally {
    declaringLiabilityId.value = null
  }
}

async function revokeSettlement(item: PayrollPaymentLiability): Promise<void> {
  if (item.settlement_signal !== 'manual' || declaringLiabilityId.value !== null) return
  declaringLiabilityId.value = item.id
  try {
    await payrollPaymentsApi.revokeSettlementDeclaration(item.id)
    toast.success(t('payroll.payments.settlement_signal.revoked'))
    await load()
  } catch (error) {
    toast.error(apiErrorMessage(error, t('payroll.payments.settlement_signal.revoke_failed')))
  } finally {
    declaringLiabilityId.value = null
  }
}

async function recognizeSettlements(): Promise<void> {
  if (recognizing.value) return
  recognizing.value = true
  try {
    const result = await payrollPaymentsApi.recognizeSettlements()
    const found = result.matched + result.signalled
    toast.success(found > 0
      ? t('payroll.payments.settlement_signal.recognized', {
          matched: result.matched,
          signalled: result.signalled,
        })
      : t('payroll.payments.settlement_signal.recognized_none'))
    if (found > 0) await load()
  } catch (error) {
    toast.error(apiErrorMessage(error, t('payroll.payments.settlement_signal.recognize_failed')))
  } finally {
    recognizing.value = false
  }
}

const { sendConfirmed } = usePaymentTargetChange()

async function createBatch(): Promise<void> {
  if (!canCreateBatch.value || creatingBatch.value) return
  creatingBatch.value = true
  const paymentDate = requestedPaymentDate(paymentDateChoice.value, today)
  try {
    const result = await sendConfirmed(confirmation => payrollPaymentsApi.createBatch({
      export_format: exportFormat.value!,
      payer_reference: payerReference.value!,
      items: selectedItems.value.map(item => ({
        liability_id: item.id,
        amount_minor: remainingMinor(item),
      })),
      ...(paymentDate === null
        ? {}
        : {
            payment_date: paymentDate,
            accept_late_payment: selectionPaymentLate.value && latePaymentConfirmed.value,
          }),
      ...(confirmation === undefined ? {} : { confirmed_target_change: confirmation }),
    }))
    if (result === null) return
    latePaymentConfirmed.value = false
    toast.success(t(
      result.replayed
        ? 'payroll.payments.batch.replayed'
        : 'payroll.payments.batch.created',
      { count: result.declared_item_count },
    ))
    selectedIds.value = []
    batchEditorOpen.value = false
    activeTab.value = 'batches'
    // Další skupina plateb běhu (jiná splatnost, typicky odvody) se předvybere hned.
    if (runShortcutRequested) runShortcutApplied.value = false
    await load()
    /*
     * Dávka bez souboru pro banku je půl kroku. Účetní ji zakládá právě proto,
     * aby soubor dostala, a musela na něj klikat zvlášť — u čtyř skupin odvodů
     * (zaměstnanci, ČSSZ, pojišťovny, FÚ) s různým dnem splatnosti to bylo
     * čtyřikrát totéž kliknutí navíc.
     *
     * Generování je idempotentní (běží přes klíč dávky), takže opakování
     * nezaloží druhý soubor. Ruční „Vygenerovat" zůstává — pro nové revize
     * i pro `manual` dávku, která soubor nemá.
     */
    const created = batches.value.find(batch => batch.id === result.batch_id)
    if (created !== undefined && created.export_format !== 'manual') {
      await generateExport(created)
    }
  } catch (error) {
    toast.error(apiErrorMessage(
      error,
      t('payroll.payments.batch.create_failed'),
    ))
  } finally {
    creatingBatch.value = false
  }
}

/*
 * Zahození dávky a změna data úhrady. Obojí běží přes dialog, který u stažené
 * nebo bance předané dávky chce potvrzení zrušení v bankovnictví. Dávku
 * s doloženou úhradou měnit nejde - tlačítka se u ní vůbec neukážou.
 */
const batchChange = ref<{ batch: PayrollPaymentBatch; mode: 'discard' | 'reschedule' } | null>(null)

function canChangeBatch(batch: PayrollPaymentBatch): boolean {
  return auth.canWrite('payroll.payments')
    && !batch.discarded
    && batch.settled_minor === 0
}

const cashPayoutBatch = ref<PayrollPaymentBatch | null>(null)

function canPayFromCash(batch: PayrollPaymentBatch): boolean {
  return auth.canWrite('payroll.payments')
    && auth.canWrite('cash.document.write')
    && batch.channel === 'cash'
    && !batch.discarded
    && batch.settled_minor < batch.declared_total_minor
}

function openBatchChange(batch: PayrollPaymentBatch, mode: 'discard' | 'reschedule'): void {
  if (!canChangeBatch(batch)) return
  batchChange.value = { batch, mode }
}

async function onBatchDiscarded(result: PayrollPaymentBatchDiscardResult): Promise<void> {
  batchChange.value = null
  if (result.discarded || result.replayed) {
    toast.success(t('payroll.payments.batch.discarded'))
  }
  await load()
}

async function onBatchRescheduled(result: PayrollPaymentBatchRescheduleResult): Promise<void> {
  batchChange.value = null
  toast.success(t('payroll.payments.batch.rescheduled', {
    date: formatDate(result.batch.planned_payment_date),
  }))
  await load()
  // Stejně jako u nové dávky: soubor pro banku se rovnou vyrobí k novému datu.
  const created = batches.value.find(batch => batch.id === result.batch.batch_id)
  if (created !== undefined && created.export_format !== 'manual') {
    await generateExport(created)
  }
}

/**
 * Co za soubor tlačítko vyrobí - podle přípony, ne podle názvu formátu.
 *
 * Formát dávky je „abo", ale soubor se jmenuje `.kpc`, a účetní hledá na disku
 * tohle. Ptát se jí, jestli chce „export", je zbytečná hádanka.
 */
function bankFileLabel(batch: PayrollPaymentBatch): string {
  return batch.export_format === 'abo'
    ? 'KPC'
    : batch.export_format.toUpperCase()
}

function hasBankFile(batch: PayrollPaymentBatch): boolean {
  return batch.exports.some(file => file.export_format === batch.export_format)
}

/**
 * Formát dávky větou, ne kódem ze sloupce.
 *
 * „abo" nebo „sepa" v seznamu nutí účetní vědět, co ta zkratka znamená;
 * zakládací formulář jí přitom nabízí tytéž formáty už pojmenované.
 */
function batchFormatLabel(batch: PayrollPaymentBatch): string {
  return t(`payroll.payments.batch.format.${batch.export_format}`)
}

/**
 * Je tahle revize nahrazená novější?
 *
 * Skrýt jde jen nahrazená revize - poslední je ta platná a zmizet nesmí,
 * jinak by u dávky nezbylo nic. Poznáme to z nejvyššího čísla revize v témž
 * formátu; server si to pak ověří ještě sám podle řetězu revizí.
 */
function isOutdatedExport(
  batch: PayrollPaymentBatch,
  file: PayrollPaymentExport,
): boolean {
  return batch.exports.some(
    other => other.export_format === file.export_format
      && other.revision_no > file.revision_no,
  )
}

/**
 * Skryje nahrazenou revizi ze seznamu.
 *
 * Soubor se nemaže: tabulka exportů je neměnná, protože je to doklad o tom,
 * co se poslalo do banky. Ze seznamu ale zmizí, aby se účetní nemusela
 * rozhodovat mezi dvěma stejně pojmenovanými doklady.
 */
async function hideExport(file: PayrollPaymentExport): Promise<void> {
  if (!auth.canWrite('payroll.payments') || hidingExportId.value !== null) return
  hidingExportId.value = file.id
  try {
    await payrollPaymentsApi.hideExport(file.id)
    toast.success(t('payroll.payments.batch.export_hidden'))
    await load()
  } catch (error) {
    toast.error(apiErrorMessage(
      error,
      t('payroll.payments.batch.export_hide_failed'),
    ))
  } finally {
    hidingExportId.value = null
  }
}

/*
 * Klíč je vázaný na dávku i formát: soubor pro banku a doklad příkazu jsou dva
 * samostatné exporty a se sdíleným klíčem by si druhý z nich odnesl archiv toho
 * prvního. Nedokončený pokus si klíč drží, aby retry nezaložil další revizi.
 */
function idempotencyKey(
  batchId: number,
  format?: PayrollPaymentExportFormat,
): string {
  const mapKey = `${batchId}:${format ?? 'batch'}`
  const pending = pendingExportKeys.get(mapKey)
  if (pending) return pending
  const random = globalThis.crypto?.randomUUID?.()
    ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`
  const key = format === undefined
    ? `payroll-export-${batchId}-${random}`
    : `payroll-export-${batchId}-${format}-${random}`
  pendingExportKeys.set(mapKey, key)
  return key
}

async function generateExport(
  batch: PayrollPaymentBatch,
  format?: PayrollPaymentExportFormat,
): Promise<void> {
  if (
    !auth.canWrite('payroll.payments')
    || batch.export_format === 'manual'
    || batch.discarded
    || generatingBatchId.value !== null
  ) return
  generatingBatchId.value = batch.id
  generatingFormat.value = format ?? null
  try {
    await (format === undefined
      ? payrollPaymentsApi.generateExport(
        batch.id,
        idempotencyKey(batch.id),
      )
      : payrollPaymentsApi.generateExport(
        batch.id,
        idempotencyKey(batch.id, format),
        format,
      ))
    pendingExportKeys.delete(`${batch.id}:${format ?? 'batch'}`)
    toast.success(t(
      (format === 'pdf' || format === 'pdf_qr')
        ? 'payroll.payments.batch.pdf_created'
        : 'payroll.payments.batch.export_created',
    ))
    await load()
  } catch (error) {
    toast.error(apiErrorMessage(
      error,
      t(
        (format === 'pdf' || format === 'pdf_qr')
          ? 'payroll.payments.batch.pdf_failed'
          : 'payroll.payments.batch.export_failed',
      ),
    ))
  } finally {
    generatingBatchId.value = null
    generatingFormat.value = null
  }
}

function exportFileLabel(file: PayrollPaymentExport): string {
  if (file.export_format === 'pdf_qr') return t('payroll.payments.batch.generate_pdf_qr')
  if (file.export_format === 'pdf') return t('payroll.payments.batch.export_document')
  return t('payroll.payments.batch.export_bank_file')
}

async function downloadExport(file: PayrollPaymentExport): Promise<void> {
  if (downloadingExportId.value !== null) return
  downloadingExportId.value = file.id
  try {
    const grant = await payrollPaymentsApi.createDownloadGrant(file.id)
    const blob = await payrollPaymentsApi.downloadExport(grant.token)
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = file.suggested_filename
    link.click()
    URL.revokeObjectURL(url)
  } catch (error) {
    toast.error(apiErrorMessage(
      error,
      t('payroll.payments.batch.download_failed'),
    ))
  } finally {
    downloadingExportId.value = null
  }
}

async function materialize(): Promise<void> {
  if (!canMaterialize.value || materializing.value) return
  materializing.value = true
  materializeFailures.value = []
  materializeWarnings.value = []
  let created = 0
  let succeeded = 0
  const failures: MaterializeFailure[] = []
  const warnings: MaterializeFailure[] = []
  for (const run of materializableRevisions.value) {
    if (run.revision_id === null) continue
    try {
      const result = await payrollPaymentsApi.materializeLiabilities(
        run.revision_id,
      )
      created += result.created_count
      succeeded += 1
      failures.push(...result.preparation_issues.map((issue, index) => ({
        key: `${run.revision_id}-issue-${index}`,
        revisionNo: run.revision_no,
        liabilityKind: issue.liability_kind ?? null,
        reason: issue.reason ?? 'support_required',
        message: issue.remediation_action ? issue.message : t('payroll.payments.preparation.support_required'),
        remediationPath: issue.remediation_path === '/payroll/runs'
          ? `/payroll/runs?period=${period.value}`
          : issue.remediation_path ?? '/admin/support',
        remediationAction: issue.remediation_action ?? 'contact_support',
        technicalDetail: issue.technical_detail ?? (issue.remediation_action ? null : issue.message),
      })))
      warnings.push(...(result.preparation_warnings ?? []).map((issue, index) => ({
        key: `${run.revision_id}-warning-${index}`,
        revisionNo: run.revision_no,
        liabilityKind: issue.liability_kind ?? null,
        reason: issue.reason,
        message: issue.message,
        remediationPath: issue.remediation_path ?? null,
        remediationAction: issue.remediation_action ?? 'contact_support',
        technicalDetail: null,
      })))
    } catch (error) {
      failures.push({
        key: `${run.revision_id}-error`,
        revisionNo: run.revision_no,
        liabilityKind: null,
        reason: 'support_required',
        message: t('payroll.payments.preparation.support_required'),
        remediationPath: '/admin/support',
        remediationAction: 'contact_support',
        technicalDetail: apiErrorMessage(error, t('payroll.payments.materialize_failed')),
      })
    }
  }
  try {
    materializeFailures.value = failures
    materializeWarnings.value = warnings
    if (created > 0 || (succeeded > 0 && failures.length === 0)) {
      toast.success(t(
        created > 0
          ? 'payroll.payments.materialized'
          : 'payroll.payments.materialized_replay',
        { count: created },
      ))
    }
    if (failures.length > 0) {
      // Toast jen upozorní; důvody drží panel, protože jich bývá víc než jeden.
      toast.error(t(
        'payroll.payments.materialize_partial_failed',
        { count: failures.length },
      ))
    }
    if (succeeded > 0) {
      await load()
    }
  } finally {
    materializing.value = false
  }
}

function reportReconciliationError(error: unknown, fallback: string): void {
  const message = apiErrorMessage(error, fallback)
  const details = isAxiosError(error) ? error.response?.data?.error : null
  const code = apiErrorCode(error)
  if (code === 'payroll_evidence_other_item' && auth.canRead('other_items') && Number.isInteger(details?.other_item_id)) {
    toast.error(message, {
      label: t('payroll.payments.settlements.open_other_item'),
      handler: async () => { await router.push({ name: 'other-item-detail', params: { id: details.other_item_id } }) },
    })
    return
  }
  if (code === 'payroll_evidence_ignored' && Number.isInteger(details?.bank_statement_id)) {
    toast.error(details.ignore_note ? `${message} ${details.ignore_note}` : message, auth.canRead('bank') ? {
      label: t('payroll.payments.settlements.open_bank_movement'),
      handler: async () => {
        await router.push({ name: 'bank-detail', params: { id: details.bank_statement_id }, query: { tx: details.bank_transaction_id, detail: '1' } })
      },
    } : undefined)
    return
  }
  toast.error(message)
}

async function matchPayment(): Promise<void> {
  const allocation = selectedAllocation.value
  const evidence = selectedMatchEvidenceItem.value
  const amountMinor = parseMinor(matchAmount.value)
  if (!allocation || !evidence || !canMatch.value || matching.value) return
  const scope = `match-${allocation.id}-${evidenceKey(evidence)}-${amountMinor}`
  matching.value = true
  try {
    await payrollPaymentsApi.match({
      allocation_id: allocation.id,
      amount_minor: amountMinor,
      evidence: evidencePayload(evidence),
      idempotency_key: reconciliationKey(scope),
    })
    pendingReconciliationKeys.delete(scope)
    toast.success(t('payroll.payments.settlements.match_success'))
    selectedAllocationId.value = null
    selectedMatchEvidence.value = null
    matchAmount.value = ''
    await load()
  } catch (error) {
    reportReconciliationError(error, t('payroll.payments.settlements.match_failed'))
  } finally {
    matching.value = false
  }
}

async function matchIncomingRefund(): Promise<void> {
  const liability = selectedIncomingLiability.value
  const evidence = selectedIncomingEvidenceItem.value
  const amountMinor = parseMinor(incomingAmount.value)
  if (!liability || !evidence || !canMatchIncoming.value || matchingIncoming.value) {
    return
  }
  const scope = `incoming-${liability.id}-${evidenceKey(evidence)}-${amountMinor}`
  matchingIncoming.value = true
  try {
    await payrollPaymentsApi.matchIncomingRefund({
      liability_id: liability.id,
      amount_minor: amountMinor,
      evidence: evidencePayload(evidence),
      idempotency_key: reconciliationKey(scope),
    })
    pendingReconciliationKeys.delete(scope)
    toast.success(t('payroll.payments.settlements.incoming_success'))
    selectedIncomingLiabilityId.value = null
    selectedIncomingEvidence.value = null
    incomingAmount.value = ''
    incomingConfirmed.value = false
    await load()
  } catch (error) {
    reportReconciliationError(error, t('payroll.payments.settlements.incoming_failed'))
  } finally {
    matchingIncoming.value = false
  }
}

const unmatchTarget = ref<PayrollPaymentMatch | null>(null)
const unmatchReason = ref('')
const unmatchError = ref('')
const unmatching = ref(false)

function openUnmatch(event: PayrollPaymentMatch): void {
  unmatchReason.value = ''
  unmatchError.value = ''
  unmatchTarget.value = event
}

async function unmatchPayment(): Promise<void> {
  const target = unmatchTarget.value
  const reason = unmatchReason.value.trim()
  if (!target || !reason || unmatching.value) return
  unmatching.value = true
  unmatchError.value = ''
  try {
    await payrollPaymentsApi.unmatch(target.id, reason)
    toast.success(t('payroll.payments.settlements.unmatch_success'))
    unmatchTarget.value = null
    if (selectedSourceMatchId.value === target.id) selectedSourceMatchId.value = null
    await load()
  } catch (error) {
    unmatchError.value = apiErrorMessage(error, t('payroll.payments.settlements.unmatch_failed'))
  } finally {
    unmatching.value = false
  }
}

async function reversePayment(): Promise<void> {
  const source = selectedSourceMatch.value
  const evidence = selectedReversalEvidenceItem.value
  const amountMinor = parseMinor(reversalAmount.value)
  if (!source || !evidence || !canReverse.value || reversing.value) return
  const scope = `reverse-${source.id}-${evidenceKey(evidence)}-${amountMinor}`
  reversing.value = true
  try {
    const reverse = source.allocation_id === null
      ? payrollPaymentsApi.reverseIncomingRefund
      : payrollPaymentsApi.reverse
    await reverse({
      source_match_id: source.id,
      amount_minor: amountMinor,
      evidence: evidencePayload(evidence),
      idempotency_key: reconciliationKey(scope),
    })
    pendingReconciliationKeys.delete(scope)
    toast.success(t('payroll.payments.settlements.reverse_success'))
    selectedSourceMatchId.value = null
    selectedReversalEvidence.value = null
    reversalAmount.value = ''
    await load()
  } catch (error) {
    reportReconciliationError(error, t('payroll.payments.settlements.reverse_failed'))
  } finally {
    reversing.value = false
  }
}

watch(selectedIds, () => {
  const anchor = selectionAnchor.value
  if (!anchor) {
    batchEditorOpen.value = false
    exportFormat.value = null
    payerReference.value = null
    return
  }
  const nextFormat = anchor.recipient_kind === 'cash'
    ? 'manual'
    : anchor.currency_code === 'CZK'
      ? 'abo'
      : anchor.currency_code === 'EUR'
        ? 'sepa'
        : null
  if (!formatSelectOptions.value.some(option =>
    option.value === exportFormat.value,
  )) {
    exportFormat.value = nextFormat
  }
  const options = payerSelectOptions.value
  if (!options.some(option => option.value === payerReference.value)) {
    payerReference.value = options[0]?.value ?? null
  }
}, { deep: true })

watch(exportFormat, () => {
  if (!payerSelectOptions.value.some(option =>
    option.value === payerReference.value,
  )) {
    payerReference.value = payerSelectOptions.value[0]?.value ?? null
  }
})

/*
 * Vybraná položka se v serverovém režimu zapamatuje jako celý objekt: jakmile
 * uživatel přepíše hledání, zmizí z nabídky, a bez uloženého objektu by spadl
 * limit částky na nulu a tlačítko by zšedlo bez vysvětlení.
 */
watch(selectedAllocationId, (id) => {
  pickedAllocation.value = id === null
    ? null
    : allocationPool.value.get(id) ?? pickedAllocation.value
  // Nová alokace = jiná měna a směr, takže dosavadní výsledky hledání
  // důkazů už nemusí platit. Znovu se ptáme prázdným dotazem.
  matchEvidenceSearchResults.value = []
  matchEvidenceSearchTruncated.value = false
  if (matchEvidenceRemote.value) void searchMatchEvidenceOptions('')
})

watch(selectedMatchEvidence, (key) => {
  if (key === null) {
    pickedMatchEvidence.value = null
    return
  }
  const found = matchEvidenceCandidates.value.find(
    item => evidenceKey(item) === key,
  )
  if (found) pickedMatchEvidence.value = found
})

watch(selectedSourceMatchId, () => {
  reversalEvidenceSearchResults.value = []
  reversalEvidenceSearchTruncated.value = false
  if (reversalEvidenceRemote.value) void searchReversalEvidenceOptions('')
})

watch(selectedReversalEvidence, (key) => {
  if (key === null) {
    pickedReversalEvidence.value = null
    return
  }
  const found = reversalEvidenceCandidates.value.find(
    item => evidenceKey(item) === key,
  )
  if (found) pickedReversalEvidence.value = found
})

watch(selectedIncomingLiabilityId, (id) => {
  pickedIncomingLiability.value = id === null
    ? null
    : incomingLiabilityPool.value.get(id) ?? pickedIncomingLiability.value
  selectedIncomingEvidence.value = null
  pickedIncomingEvidence.value = null
  incomingEvidenceSearchResults.value = []
  incomingEvidenceSearchTruncated.value = false
  incomingAmount.value = ''
  incomingConfirmed.value = false
  if (incomingEvidenceRemote.value) void searchIncomingEvidenceOptions('')
})

watch(incomingEvidenceKind, () => {
  selectedIncomingEvidence.value = null
  pickedIncomingEvidence.value = null
  incomingEvidenceSearchResults.value = []
  incomingEvidenceSearchTruncated.value = false
  incomingAmount.value = ''
  incomingConfirmed.value = false
  if (incomingEvidenceRemote.value) void searchIncomingEvidenceOptions('')
})

watch(selectedIncomingEvidence, (key) => {
  if (key === null) {
    pickedIncomingEvidence.value = null
    incomingAmount.value = ''
    incomingConfirmed.value = false
    return
  }
  const found = incomingEvidenceCandidates.value.find(
    item => evidenceKey(item) === key,
  )
  if (found) pickedIncomingEvidence.value = found
  incomingAmount.value = incomingLimitMinor.value > 0
    ? minorInput(incomingLimitMinor.value)
    : ''
  incomingConfirmed.value = false
})

watch(incomingAmount, (value, previous) => {
  if (value !== previous && incomingConfirmed.value) {
    incomingConfirmed.value = false
  }
})

watch([selectedAllocationId, selectedMatchEvidence], () => {
  const options = matchEvidenceCandidates.value
  if (!options.some(
    item => evidenceKey(item) === selectedMatchEvidence.value,
  )) {
    selectedMatchEvidence.value = options[0]
      ? evidenceKey(options[0])
      : null
    return
  }
  matchAmount.value = matchLimitMinor.value > 0
    ? minorInput(matchLimitMinor.value)
    : ''
})

watch([selectedSourceMatchId, selectedReversalEvidence], () => {
  const options = reversalEvidenceCandidates.value
  if (!options.some(
    item => evidenceKey(item) === selectedReversalEvidence.value,
  )) {
    selectedReversalEvidence.value = options[0]
      ? evidenceKey(options[0])
      : null
    return
  }
  reversalAmount.value = reversalLimitMinor.value > 0
    ? minorInput(reversalLimitMinor.value)
    : ''
})

onMounted(load)
</script>

<template>
  <div class="space-y-6">
    <header class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 class="text-2xl font-semibold text-neutral-900">{{ t('payroll.payments.title') }}</h1>
        <p class="mt-1 max-w-3xl text-sm text-neutral-500">{{ t('payroll.payments.subtitle') }}</p>
      </div>
      <div class="flex flex-wrap items-end gap-2">
        <label class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.payments.period') }}</span>
          <input
            v-model="period"
            type="month"
            min="2024-01"
            class="h-9 rounded-md border border-neutral-300 bg-surface px-3 text-sm focus:border-payroll-500 focus:ring-payroll-500/20"
            @change="changePeriod"
          >
        </label>
        <button type="button" :class="btnOutline('neutral')" :disabled="loading" @click="load">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.cycle" />
          </svg>
          {{ t('payroll.payments.reload') }}
        </button>
        <!--
          Totéž rozpoznání běží samo po importu výpisu i po skenu avíz; tady je
          pro případ, kdy účetní nechce čekat na další běh.
        -->
        <button
          v-if="auth.canWrite('payroll.payments')"
          type="button"
          :class="btnOutline('success')"
          :disabled="recognizing"
          :title="t('payroll.payments.settlement_signal.recognize_hint')"
          data-test="recognize-settlements"
          @click="recognizeSettlements"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.badgeCheck" />
          </svg>
          {{ t('payroll.payments.settlement_signal.recognize') }}
        </button>
        <!--
          Hlavní akce stránky. Když není co zhmotnit, nese s sebou i větu proč —
          dřív to vysvětlení viselo jen v prázdném stavu (`empty_blocked`), takže
          u neprázdného seznamu uživatel mačkal mrtvé tlačítko bez nápovědy.
        -->
        <div v-if="auth.canWrite('payroll.payments')" class="flex flex-col items-start gap-1.5">
          <button
            type="button"
            :class="btnFilled('primary')"
            :disabled="!canMaterialize || materializing"
            :title="disabledTitle(!canMaterialize, materializeBlockedReason)"
            data-test="materialize"
            @click="materialize"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.coin" />
            </svg>
            {{ materializing ? t('payroll.payments.materializing') : t('payroll.payments.materialize') }}
          </button>
          <p v-if="materializeBlockedReason" :class="BTN_DISABLED_NOTE" data-test="materialize-blocked">
            {{ materializeBlockedReason }}
            <!--
              Věta jmenuje Mzdové běhy, ale zůstávala prostým textem: účetní se
              tam proklikávala menu a hledala období znovu. Po selhání načtení
              odkaz nedává smysl — tam je řešením tlačítko Načíst znovu vedle.
            -->
            <RouterLink
              v-if="!loadFailed"
              :to="{ name: 'payroll-runs', query: { period } }"
              class="underline decoration-dotted underline-offset-2"
              data-test="materialize-blocked-link"
            >
              {{ t('payroll.payments.materialize_blocked_link') }}
            </RouterLink>
          </p>
        </div>
      </div>
    </header>

    <section
      v-if="accidentInsurancePending && !loading && !materializeFailures.length"
      class="rounded-xl border border-warning-500/40 bg-warning-50 p-4 text-sm text-warning-800"
      data-test="accident-insurance-pending"
    >
      <p class="font-semibold">{{ t('payroll.payments.accident_insurance_pending_title') }}</p>
      <p class="mt-0.5 max-w-prose leading-snug">{{ t('payroll.payments.accident_insurance_pending_body') }}</p>
      <button
        v-if="canMaterialize"
        type="button"
        :class="[btnOutline('warning'), 'mt-2 whitespace-nowrap']"
        :disabled="materializing"
        data-test="accident-insurance-materialize"
        @click="materialize"
      >
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.coin" /></svg>
        {{ materializing ? t('payroll.payments.materializing') : t('payroll.payments.materialize') }}
      </button>
    </section>

    <!--
      Příprava závazků padá po jednotlivých bězích, takže důvodů bývá víc.
      Panel místo toastu: uživatel musí vidět, KTERÁ revize neprošla a proč.
    -->
    <section
      v-if="materializeFailures.length"
      class="rounded-xl border border-danger-500/40 bg-danger-50 p-4 text-sm text-danger-700"
      data-test="materialize-error"
    >
      <div class="flex flex-wrap items-start justify-between gap-3">
        <p class="font-semibold">
          {{ t('payroll.payments.materialize_failures', {
            count: materializeFailures.length,
          }) }}
        </p>
        <button :class="btnOutline('neutral')" @click="materializeFailures = []">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('common.close') }}
        </button>
      </div>
      <ul class="mt-2 space-y-2">
        <li
          v-for="failure in materializeFailures"
          :key="failure.key"
          data-test="materialize-error-row"
          class="border-t border-danger-500/20 pt-2 first:border-t-0 first:pt-0"
        >
          <p v-if="failure.revisionNo !== null" class="font-medium">
            {{ t('payroll.payments.batch.revision', { revision: failure.revisionNo }) }}
          </p>
          <p class="font-medium">{{ kindLabel(failure.liabilityKind ?? '') }}</p>
          <p class="mt-0.5 max-w-prose leading-snug">{{ failure.message }}</p>
          <RouterLink
            v-if="failure.remediationPath"
            :to="failure.remediationPath"
            :class="[btnOutline('warning'), 'mt-2 whitespace-nowrap']"
            data-test="materialize-remediation"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.link" /></svg>
            {{ t(`payroll.payments.preparation.${failure.remediationAction}`) }}
          </RouterLink>
          <details v-if="failure.technicalDetail" class="mt-2" data-test="materialize-technical-details">
            <summary class="cursor-pointer">{{ t('payroll.payments.preparation.technical_details') }}</summary>
            <p class="mt-1 break-words">{{ failure.technicalDetail }}</p>
            <p class="mt-1 font-mono text-xs">{{ failure.liabilityKind }} · {{ failure.reason }}</p>
          </details>
        </li>
      </ul>
    </section>

    <section
      v-if="materializeWarnings.length"
      class="rounded-xl border border-warning-500/40 bg-warning-50 p-4 text-sm text-warning-800"
      data-test="materialize-warning"
    >
      <div class="flex flex-wrap items-start justify-between gap-3">
        <p class="font-semibold">
          {{ t('payroll.payments.materialize_warnings', { count: materializeWarnings.length }) }}
        </p>
        <button :class="btnOutline('neutral')" class="whitespace-nowrap" @click="materializeWarnings = []">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('common.close') }}
        </button>
      </div>
      <ul class="mt-2 space-y-2">
        <li
          v-for="warning in materializeWarnings"
          :key="warning.key"
          data-test="materialize-warning-row"
          class="border-t border-warning-500/20 pt-2 first:border-t-0 first:pt-0"
        >
          <p v-if="warning.revisionNo !== null" class="font-medium">
            {{ t('payroll.payments.batch.revision', { revision: warning.revisionNo }) }}
          </p>
          <p class="font-medium">{{ kindLabel(warning.liabilityKind ?? '') }}</p>
          <p class="mt-0.5 max-w-prose leading-snug">{{ warning.message }}</p>
          <RouterLink
            v-if="warning.remediationPath"
            :to="warning.remediationPath"
            :class="[btnOutline('warning'), 'mt-2 whitespace-nowrap']"
            data-test="materialize-warning-remediation"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.link" /></svg>
            {{ t(`payroll.payments.preparation.${warning.remediationAction}`) }}
          </RouterLink>
        </li>
      </ul>
    </section>

    <section
      v-if="runShortcutRequested && activeTab === 'liabilities' && runShortcutState !== 'ready'"
      data-test="run-payment-shortcut"
      class="flex items-start gap-3 rounded-xl border border-payroll-200 bg-payroll-50/50 p-4 text-sm text-neutral-700"
    >
      <svg class="mt-0.5 h-5 w-5 shrink-0 text-payroll-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path :d="ICONS.coin" />
      </svg>
      <div>
        <p class="font-semibold text-neutral-900">
          {{ t(`payroll.payments.run_shortcut.${runShortcutState ?? 'loading'}`) }}
        </p>
        <p class="mt-1 leading-snug">
          {{ runShortcutState === 'empty'
              ? t('payroll.payments.run_shortcut.empty_hint')
              : t('payroll.payments.run_shortcut.loading_hint') }}
        </p>
      </div>
    </section>

    <nav class="flex gap-1 overflow-x-auto border-b border-neutral-200" :aria-label="t('payroll.payments.tabs_label')">
      <button
        v-for="tab in (['liabilities', 'batches', 'settlements'] as const)"
        :key="tab"
        type="button"
        class="inline-flex items-center gap-1.5 cursor-pointer whitespace-nowrap border-b-2 px-4 py-3 text-sm font-medium transition-colors"
        :class="activeTab === tab
          ? 'border-payroll-500 text-payroll-600'
          : 'border-transparent text-neutral-600 hover:border-neutral-300 hover:text-neutral-900'"
        @click="activeTab = tab"
      >
        <TabIcon :name="tabIcons[tab]" />
        {{ t(`payroll.payments.tabs.${tab}`) }}
      </button>
    </nav>

    <div
      v-if="!auth.canWrite('payroll.payments')"
      class="rounded-xl border border-neutral-200 bg-neutral-50 p-4 text-sm text-neutral-600"
    >
      {{ t('payroll.payments.readonly_hint') }}
    </div>

    <template v-if="activeTab === 'liabilities'">
      <section class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <article class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm">
          <p class="text-xs font-medium uppercase tracking-wide text-neutral-500">{{ t('payroll.payments.total_liabilities') }}</p>
          <p class="mt-2 text-xl font-semibold text-neutral-900">{{ formatMoney(totals.amount) }}</p>
        </article>
        <article class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm">
          <p class="text-xs font-medium uppercase tracking-wide text-neutral-500">{{ t('payroll.payments.total_batched') }}</p>
          <p class="mt-2 text-xl font-semibold text-payroll-700">{{ formatMoney(totals.allocated) }}</p>
        </article>
        <article class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm">
          <p class="text-xs font-medium uppercase tracking-wide text-neutral-500">{{ t('payroll.payments.total_settled') }}</p>
          <p class="mt-2 text-xl font-semibold text-success-700">{{ formatMoney(totals.settled) }}</p>
        </article>
      </section>

      <section
        v-if="auth.canWrite('payroll.payments') && hasSelectableItems"
        class="sticky top-0 z-10 flex min-h-12 flex-wrap items-center justify-between gap-2 rounded-lg border border-neutral-200 bg-surface px-3 py-2 shadow-sm"
        data-test="payment-selection-bar"
      >
        <p class="text-sm text-neutral-700 tabular-nums" aria-live="polite" data-test="batch-selection-summary">
          {{ paymentSelectionSummary }}
        </p>
        <div class="flex flex-wrap items-center gap-2">
          <button type="button" :class="btnOutlineSm('neutral')" :disabled="selectedItems.length === 0" @click="selectedIds = []">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
            {{ t('payroll.payments.batch.clear_selection') }}
          </button>
          <button type="button" :class="btnFilledSm('primary')" :disabled="selectedItems.length === 0 || loading" data-test="open-payment-batch-editor" @click="batchEditorOpen = true">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
            {{ t('payroll.payments.batch.new_title') }}
          </button>
        </div>
      </section>

      <Modal
        v-if="batchEditorOpen && selectedItems.length > 0 && auth.canWrite('payroll.payments')"
        :title="t('payroll.payments.batch.new_title')"
        width-class="max-w-2xl"
        @close="!creatingBatch && (batchEditorOpen = false)"
      >
        <p class="mb-4 text-sm font-medium text-neutral-800">{{ paymentSelectionSummary }}</p>
        <p v-if="selectionAnchor?.recipient_kind === 'cash'" data-test="payment-cash-batch" class="text-sm text-neutral-700">
          {{ t('payroll.payments.batch.cash_hint') }}
        </p>
        <div v-else class="grid grid-cols-1 gap-4 sm:grid-cols-2" data-test="payment-batch-editor">
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">
              {{ t('payroll.payments.batch.export_format') }}
            </span>
            <SearchableSelect
              v-model="exportFormat"
              :options="formatSelectOptions"
              :clearable="false"
              accent="payroll"
              :placeholder="t('payroll.payments.batch.select_format')"
            />
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">
              {{ t('payroll.payments.batch.payer_account') }}
            </span>
            <SearchableSelect
              v-model="payerReference"
              :options="payerSelectOptions"
              :clearable="false"
              accent="payroll"
              :placeholder="t('payroll.payments.batch.select_payer')"
              :no-results-label="t('payroll.payments.batch.no_payer')"
            />
          </label>
        </div>
        <PayrollPaymentDateChoice
          v-model="paymentDateChoice"
          v-model:late-confirmed="latePaymentConfirmed"
          class="mt-4"
          :default-date="selectionDefaultDate"
          :cash="selectionAnchor?.recipient_kind === 'cash'"
          :today="today"
          :disabled="creatingBatch"
          test-id="batch-payment-date"
        />
        <p
          v-if="payerSelectOptions.length === 0"
          class="mt-3 text-sm text-warning-700"
        >
          {{ t('payroll.payments.batch.no_payer_hint') }}
          <RouterLink to="/bank?tab=accounts" class="font-medium underline" data-test="batch-no-payer-link">{{ t('payroll.payments.batch.no_payer_link') }}</RouterLink>
        </p>
        <template #footer>
          <div class="flex flex-wrap justify-end gap-2">
            <button type="button" :class="btnOutline('neutral')" :disabled="creatingBatch" @click="batchEditorOpen = false">{{ t('common.close') }}</button>
            <button type="button" :class="btnFilled('primary')" :disabled="!canCreateBatch || creatingBatch" data-test="create-payroll-payment-batch" @click="createBatch">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
              {{ t(creatingBatch ? 'payroll.payments.batch.creating' : 'payroll.payments.batch.create') }}
            </button>
          </div>
        </template>
      </Modal>

      <!-- Pořadí stavů: načítá se → selhalo → prázdno → data. -->
      <div v-if="loading" class="space-y-3">
        <div v-for="index in 4" :key="index" class="h-20 animate-pulse rounded-xl bg-neutral-100" />
      </div>
      <EmptyState
        v-else-if="loadFailed"
        variant="failed"
        boxed
        data-test="load-failed"
        :message="t('payroll.payments.load_failed_hint')"
        @action="load"
      />
      <section v-else-if="items.length === 0" class="rounded-xl border border-dashed border-neutral-300 bg-surface px-5 py-12 text-center">
        <svg class="mx-auto h-10 w-10 text-neutral-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
          <path :d="ICONS.coin" />
        </svg>
        <h2 class="mt-3 font-semibold text-neutral-900">{{ t('payroll.payments.empty') }}</h2>
        <p class="mx-auto mt-1 max-w-xl text-sm text-neutral-500">
          {{ materializableRevisions.length ? t('payroll.payments.empty_ready') : t('payroll.payments.empty_blocked') }}
        </p>
      </section>

      <template v-else>
        <section data-layout="desktop" class="hidden overflow-hidden rounded-xl border border-neutral-200 bg-surface shadow-sm md:block">
          <div class="flex flex-wrap items-center justify-end gap-2 border-b border-neutral-200 px-4 py-2">
            <ColumnPicker class="hidden md:block" :ctrl="tbl" />
            <DensityToggle class="hidden md:block" :ctrl="tbl" />
          </div>
          <div class="overflow-x-auto">
            <table v-column-labels="tbl" class="min-w-full divide-y divide-neutral-200 text-sm" :class="tbl.densityClass.value">
              <thead class="bg-neutral-50 text-left text-xs uppercase tracking-wide text-neutral-500">
                <tr>
                  <th v-if="auth.canWrite('payroll.payments') && hasSelectableItems" class="w-12 px-4 py-3">
                    <input
                      type="checkbox"
                      class="h-4 w-4 rounded border-neutral-300 text-payroll-600 focus:ring-payroll-500"
                      :checked="selectedIds.length > 0"
                      :aria-label="t('payroll.payments.batch.select_all')"
                      @change="toggleAll"
                    >
                  </th>
                  <th v-if="tbl.isVisible('recipient')" class="px-4 py-3">{{ t('payroll.payments.recipient_label') }}</th>
                  <th v-if="tbl.isVisible('kind')" class="px-4 py-3">{{ t('payroll.payments.kind_label') }}</th>
                  <th v-if="tbl.isVisible('destination')" class="px-4 py-3">{{ t('payroll.payments.destination') }}</th>
                  <th v-if="tbl.isVisible('due_on')" class="px-4 py-3">{{ t('payroll.payments.due_on') }}</th>
                  <th v-if="tbl.isVisible('amount')" class="px-4 py-3 text-right">{{ t('payroll.payments.amount') }}</th>
                  <th v-if="tbl.isVisible('settled')" class="px-4 py-3 text-right">{{ t('payroll.payments.settled') }}</th>
                  <th v-if="tbl.isVisible('status')" class="px-4 py-3">{{ t('payroll.payments.status') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-neutral-100">
                <tr v-for="item in items" :key="item.id">
                  <td v-if="auth.canWrite('payroll.payments') && hasSelectableItems" class="px-4 py-3">
                    <input
                      type="checkbox"
                      class="h-4 w-4 rounded border-neutral-300 text-payroll-600 focus:ring-payroll-500 disabled:cursor-not-allowed disabled:opacity-40"
                      :checked="isSelected(item.id)"
                      :disabled="!isSelected(item.id) && !isSelectable(item)"
                      :title="selectionBlockedReason(item) ?? undefined"
                      :aria-label="t('payroll.payments.batch.select_employee', {
                        name: recipientName(item),
                      })"
                      @change="toggleSelection(item)"
                    >
                  </td>
                  <td v-if="tbl.isVisible('recipient')" class="px-4 py-3">
                    <div class="font-medium text-neutral-900">{{ recipientName(item) }}</div>
                    <div v-if="/^\d+$/.test(item.institution_code ?? '')" class="mt-0.5 text-xs text-neutral-500">
                      {{ item.institution_code }}
                    </div>
                  </td>
                  <td v-if="tbl.isVisible('kind')" class="px-4 py-3 text-neutral-700">{{ kindLabel(item.liability_kind) }}</td>
                  <td v-if="tbl.isVisible('destination')" class="px-4 py-3 text-neutral-600">
                    <div>{{ t(`payroll.payments.recipient.${item.recipient_kind}`) }}</div>
                    <div v-if="item.payment_target_masked" class="mt-0.5 text-xs text-neutral-500">
                      {{ item.payment_target_masked }}
                    </div>
                    <div v-if="item.payout_changed_to_bank" class="mt-0.5 max-w-56 text-xs text-warning-700" data-test="payout-changed-to-bank">
                      {{ t('payroll.payments.payout_changed_to_bank') }}
                      <RouterLink :to="{ path: '/payroll/runs', query: { period } }" class="font-medium underline">{{ t('payroll.payments.payout_changed_open_run') }}</RouterLink>
                    </div>
                    <span
                      v-if="item.recipient_kind === 'bank' && item.payment_target_status === 'ready'"
                      class="mt-1 inline-flex rounded-full bg-success-50 px-2 py-0.5 text-xs font-medium text-success-700"
                    >
                      {{ t('payroll.payments.target.ready') }}
                    </span>
                  </td>
                  <td v-if="tbl.isVisible('due_on')" class="whitespace-nowrap px-4 py-3 text-neutral-600">{{ formatDate(item.due_on) }}</td>
                  <td v-if="tbl.isVisible('amount')" class="whitespace-nowrap px-4 py-3 text-right font-medium" :class="item.direction === 'incoming' ? 'text-success-700' : 'text-neutral-900'">
                    {{ formatMoney(signed(item, item.amount_minor), item.currency_code) }}
                  </td>
                  <td v-if="tbl.isVisible('settled')" class="whitespace-nowrap px-4 py-3 text-right text-neutral-600">{{ formatMoney(signed(item, item.settled_minor), item.currency_code) }}</td>
                  <td v-if="tbl.isVisible('status')" class="px-4 py-3">
                    <div class="flex flex-wrap items-center gap-1">
                      <span class="rounded-full px-2 py-1 text-xs font-medium" :class="stateClass(item.state)">{{ stateLabel(item.state) }}</span>
                      <span v-if="item.revision_kind === 'correction'" class="rounded-full bg-warning-50 px-2 py-1 text-xs font-medium text-warning-700">
                        {{ t('payroll.payments.correction') }}
                      </span>
                      <span
                        v-if="item.settlement_signal"
                        class="rounded-full bg-success-50 px-2 py-1 text-xs font-medium text-success-700"
                        :title="t('payroll.payments.settlement_signal.hint', {
                          date: item.settlement_signal_paid_on ? formatDate(item.settlement_signal_paid_on) : '',
                        })"
                        data-test="settlement-signal"
                      >
                        {{ t(`payroll.payments.settlement_signal.badge.${item.settlement_signal}`) }}
                      </span>
                      <button
                        v-if="canDeclareSettlement(item)"
                        type="button"
                        :class="btnOutlineSm('success')"
                        :disabled="declaringLiabilityId !== null"
                        data-test="declare-settlement"
                        @click="declareSettlement(item)"
                      >
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                          <path :d="ICONS.checkCircle" />
                        </svg>
                        {{ t('payroll.payments.settlement_signal.declare') }}
                      </button>
                      <button
                        v-else-if="item.settlement_signal === 'manual' && auth.canWrite('payroll.payments')"
                        type="button"
                        :class="btnOutlineSm('neutral')"
                        :disabled="declaringLiabilityId !== null"
                        data-test="revoke-settlement"
                        @click="revokeSettlement(item)"
                      >
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                          <path :d="ICONS.uturn" />
                        </svg>
                        {{ t('payroll.payments.settlement_signal.revoke') }}
                      </button>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <!-- Místo sloupce zakázaných zaškrtávátek jedna věta, proč vybírat není co. -->
          <p
            v-if="nothingToSelectReason && auth.canWrite('payroll.payments')"
            class="border-t border-neutral-100 px-4 py-3 text-sm text-neutral-500"
            data-test="nothing-to-select"
          >
            {{ nothingToSelectReason }}
          </p>
        </section>

        <section data-layout="mobile" class="grid grid-cols-1 gap-3 md:hidden">
          <article v-for="item in items" :key="item.id" class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-2">
              <div class="flex min-w-0 items-start gap-3">
                <input
                  v-if="auth.canWrite('payroll.payments') && hasSelectableItems"
                  type="checkbox"
                  class="mt-1 h-4 w-4 shrink-0 rounded border-neutral-300 text-payroll-600 focus:ring-payroll-500 disabled:cursor-not-allowed disabled:opacity-40"
                  :checked="isSelected(item.id)"
                  :disabled="!isSelected(item.id) && !isSelectable(item)"
                  :title="selectionBlockedReason(item) ?? undefined"
                  :aria-label="t('payroll.payments.batch.select_employee', {
                    name: recipientName(item),
                  })"
                  @change="toggleSelection(item)"
                >
                <div class="min-w-0">
                  <h2 class="truncate font-semibold text-neutral-900">{{ recipientName(item) }}</h2>
                  <p class="mt-1 text-sm text-neutral-600">
                    {{ kindLabel(item.liability_kind) }}
                    <template v-if="/^\d+$/.test(item.institution_code ?? '')"> · {{ item.institution_code }}</template>
                  </p>
                </div>
              </div>
              <div class="flex flex-wrap justify-end gap-1">
                <span class="rounded-full px-2 py-1 text-xs font-medium" :class="stateClass(item.state)">{{ stateLabel(item.state) }}</span>
                <span v-if="item.revision_kind === 'correction'" class="rounded-full bg-warning-50 px-2 py-1 text-xs font-medium text-warning-700">
                  {{ t('payroll.payments.correction') }}
                </span>
                <span
                  v-if="item.settlement_signal"
                  class="rounded-full bg-success-50 px-2 py-1 text-xs font-medium text-success-700"
                  :title="t('payroll.payments.settlement_signal.hint', {
                    date: item.settlement_signal_paid_on ? formatDate(item.settlement_signal_paid_on) : '',
                  })"
                >
                  {{ t(`payroll.payments.settlement_signal.badge.${item.settlement_signal}`) }}
                </span>
              </div>
            </div>
            <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
              <div>
                <dt class="text-xs text-neutral-500">{{ t('payroll.payments.destination') }}</dt>
                <dd class="mt-0.5 text-neutral-800">
                  {{ t(`payroll.payments.recipient.${item.recipient_kind}`) }}
                  <span v-if="item.payment_target_masked" class="block text-xs text-neutral-500">
                    {{ item.payment_target_masked }}
                  </span>
                  <span v-if="item.payout_changed_to_bank" class="block text-xs text-warning-700">
                    {{ t('payroll.payments.payout_changed_to_bank') }}
                    <RouterLink :to="{ path: '/payroll/runs', query: { period } }" class="font-medium underline">{{ t('payroll.payments.payout_changed_open_run') }}</RouterLink>
                  </span>
                  <span
                    v-if="item.recipient_kind === 'bank' && item.payment_target_status === 'ready'"
                    class="mt-1 inline-flex rounded-full bg-success-50 px-2 py-0.5 text-xs font-medium text-success-700"
                  >
                    {{ t('payroll.payments.target.ready') }}
                  </span>
                </dd>
              </div>
              <div>
                <dt class="text-xs text-neutral-500">{{ t('payroll.payments.due_on') }}</dt>
                <dd class="mt-0.5 text-neutral-800">{{ formatDate(item.due_on) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-neutral-500">{{ t('payroll.payments.amount') }}</dt>
                <dd class="mt-0.5 font-semibold text-neutral-900">{{ formatMoney(signed(item, item.amount_minor), item.currency_code) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-neutral-500">{{ t('payroll.payments.settled') }}</dt>
                <dd class="mt-0.5 text-neutral-800">{{ formatMoney(signed(item, item.settled_minor), item.currency_code) }}</dd>
              </div>
            </dl>
            <div v-if="canDeclareSettlement(item) || (item.settlement_signal === 'manual' && auth.canWrite('payroll.payments'))" class="mt-3 flex flex-wrap gap-2">
              <button
                v-if="canDeclareSettlement(item)"
                type="button"
                :class="btnOutlineSm('success')"
                :disabled="declaringLiabilityId !== null"
                @click="declareSettlement(item)"
              >
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path :d="ICONS.checkCircle" />
                </svg>
                {{ t('payroll.payments.settlement_signal.declare') }}
              </button>
              <button
                v-else
                type="button"
                :class="btnOutlineSm('neutral')"
                :disabled="declaringLiabilityId !== null"
                @click="revokeSettlement(item)"
              >
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path :d="ICONS.uturn" />
                </svg>
                {{ t('payroll.payments.settlement_signal.revoke') }}
              </button>
            </div>
          </article>
        </section>

        <PaginationBar
          :page="currentPage"
          :per-page="pageSize"
          :total="total"
          @update:page="goToPage"
        />
      </template>
    </template>

    <template v-else-if="activeTab === 'batches'">
      <PayrollBankPaymentSubmission :batches="batches" :can-write="auth.canWrite('payroll.payments')" :initial-batch-id="returnedBankBatchId" />
      <div v-if="loading" class="space-y-3">
        <div v-for="index in 3" :key="index" class="h-24 animate-pulse rounded-xl bg-neutral-100" />
      </div>
      <section
        v-else-if="batches.length === 0"
        class="rounded-xl border border-dashed border-neutral-300 bg-surface px-5 py-12 text-center"
      >
        <svg class="mx-auto h-10 w-10 text-neutral-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
          <path :d="ICONS.coin" />
        </svg>
        <h2 class="mt-3 font-semibold text-neutral-900">
          {{ t('payroll.payments.batch.empty') }}
        </h2>
        <p class="mx-auto mt-1 max-w-xl text-sm text-neutral-500">
          {{ t('payroll.payments.batch.empty_hint') }}
        </p>
      </section>
      <template v-else>
        <section data-layout="batch-desktop" class="hidden overflow-hidden rounded-xl border border-neutral-200 bg-surface shadow-sm md:block">
          <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-neutral-200 text-sm">
              <thead class="bg-neutral-50 text-left text-xs uppercase tracking-wide text-neutral-500">
                <tr>
                  <th class="px-4 py-3">{{ t('payroll.payments.batch.date') }}</th>
                  <th class="px-4 py-3">{{ t('payroll.payments.batch.format_label') }}</th>
                  <th class="px-4 py-3 text-right">{{ t('payroll.payments.batch.items') }}</th>
                  <th class="px-4 py-3 text-right">{{ t('payroll.payments.batch.total') }}</th>
                  <th class="px-4 py-3">{{ t('payroll.payments.batch.exports') }}</th>
                  <th class="px-4 py-3 text-right">{{ t('payroll.payments.batch.actions') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-neutral-100">
                <tr
                  v-for="batch in batches"
                  :key="batch.id"
                  class="align-top"
                  :class="batch.discarded ? 'bg-neutral-50 text-neutral-500' : ''"
                  :data-test="batch.discarded ? 'batch-discarded' : 'batch-live'"
                >
                  <td class="px-4 py-3 text-neutral-700">
                    <span class="whitespace-nowrap" :class="batch.discarded ? 'line-through' : ''">{{ formatDate(batch.planned_payment_date) }}</span>
                    <span
                      v-if="batch.discarded"
                      class="mt-1 block w-fit rounded-full bg-neutral-200 px-2 py-0.5 text-xs font-medium text-neutral-700"
                      :title="t('payroll.payments.batch.discarded_hint')"
                      data-test="batch-discarded-badge"
                    >
                      {{ t('payroll.payments.batch.discarded_badge', { date: formatDate(batch.discarded_at) }) }}
                    </span>
                    <span
                      v-else-if="batch.payment_date_mode === 'earlier' && batch.default_payment_date"
                      class="mt-0.5 block text-xs text-neutral-500"
                      data-test="batch-date-earlier"
                    >
                      {{ t('payroll.payments.batch.mode_earlier', { date: formatDate(batch.default_payment_date) }) }}
                    </span>
                    <span
                      v-else-if="batch.payment_date_mode === 'later' && batch.default_payment_date"
                      class="mt-0.5 block text-xs font-medium text-danger-700"
                      data-test="batch-date-later"
                    >
                      {{ t('payroll.payments.batch.mode_later', { date: formatDate(batch.default_payment_date) }) }}
                    </span>
                    <!--
                      Datum příkazu není zákonný termín: u odvodů se posílá dřív,
                      aby částka stihla být PŘIPSÁNA. Bez téhle věty vypadá dřívější
                      datum jako chyba a účetní ho „opraví" na zákonný termín.
                    -->
                    <span
                      v-else-if="batch.is_shifted && batch.statutory_due_on"
                      class="mt-0.5 block text-xs text-neutral-500"
                      data-test="batch-statutory-due"
                    >
                      {{ t('payroll.payments.batch.shifted_from_statutory', {
                        date: formatDate(batch.statutory_due_on),
                      }) }}
                    </span>
                  </td>
                  <td class="px-4 py-3">
                    <span
                      class="inline-block rounded-md bg-payroll-50 px-2 py-1 text-xs font-medium text-payroll-700"
                      data-test="batch-format"
                    >
                      {{ batchFormatLabel(batch) }}
                    </span>
                  </td>
                  <td class="px-4 py-3 text-right text-neutral-700">
                    {{ batch.declared_item_count }}
                  </td>
                  <td class="whitespace-nowrap px-4 py-3 text-right font-medium text-neutral-900">
                    {{ formatMoney(batch.declared_total_minor, batch.currency_code) }}
                  </td>
                  <td class="px-4 py-3">
                    <div v-if="batch.exports.length" class="space-y-2">
                      <div v-for="file in batch.exports" :key="file.id" class="flex flex-wrap items-center gap-2">
                        <span class="text-neutral-700">
                          {{ exportFileLabel(file) }}
                          ·
                          {{ t('payroll.payments.batch.revision', { revision: file.revision_no }) }}
                        </span>
                        <span class="text-xs text-neutral-500">
                          {{ formatFileSize(file.size_bytes) }} · {{ formatDateTime(file.created_at) }}
                        </span>
                        <button
                          v-if="auth.canWrite('payroll.payments') && !batch.discarded"
                          type="button"
                          :class="btnOutlineSm('neutral')"
                          :disabled="downloadingExportId !== null"
                          @click="downloadExport(file)"
                        >
                          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path :d="ICONS.download" />
                          </svg>
                          {{ downloadingExportId === file.id
                            ? t('payroll.payments.batch.downloading')
                            : t('payroll.payments.batch.download') }}
                        </button>
                        <!-- Nahrazenou revizi jde odklidit ze seznamu; platná zůstává vždy. -->
                        <button
                          v-if="auth.canWrite('payroll.payments') && !batch.discarded && isOutdatedExport(batch, file)"
                          type="button"
                          class="cursor-pointer rounded-md border border-danger-200 px-1.5 py-1 text-danger-600 hover:bg-danger-50 disabled:cursor-default disabled:opacity-50"
                          :disabled="hidingExportId !== null"
                          :title="t('payroll.payments.batch.hide_export_hint')"
                          :aria-label="t('payroll.payments.batch.hide_export_hint')"
                          data-test="hide-export"
                          @click="hideExport(file)"
                        >
                          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path d="M6 6l12 12M18 6L6 18" stroke-linecap="round" />
                          </svg>
                        </button>
                      </div>
                    </div>
                    <span v-else class="text-neutral-500">
                      {{ batch.export_format === 'manual'
                        ? t('payroll.payments.batch.manual')
                        : t('payroll.payments.batch.no_export') }}
                    </span>
                  </td>
                  <td class="px-4 py-3 text-right">
                    <div
                      v-if="auth.canWrite('payroll.payments') && !batch.discarded"
                      class="flex flex-wrap justify-end gap-2"
                    >
                      <button
                        v-if="batch.export_format !== 'manual'"
                        type="button"
                        :class="hasBankFile(batch) ? btnOutlineSm('neutral') : btnFilledSm('primary')"
                        :disabled="generatingBatchId !== null"
                        @click="generateExport(batch)"
                      >
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                          <path :d="ICONS.plus" />
                        </svg>
                        {{ generatingBatchId === batch.id && generatingFormat === null
                          ? t('payroll.payments.batch.generating')
                          : t('payroll.payments.batch.generate', {
                            format: bankFileLabel(batch),
                          }) }}
                      </button>
                      <!--
                        Doklad příkazu je tisková příloha k souboru pro banku, ne
                        jeho náhrada: vzniká z týchž zmrazených instrukcí dávky.
                      -->
                      <button
                        v-if="batch.export_format !== 'manual'"
                        type="button"
                        data-test="batch-generate-pdf"
                        :class="btnOutlineSm('neutral')"
                        :disabled="generatingBatchId !== null"
                        @click="generateExport(batch, 'pdf')"
                      >
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                          <path :d="ICONS.download" />
                        </svg>
                        {{ generatingBatchId === batch.id && generatingFormat === 'pdf'
                          ? t('payroll.payments.batch.generating')
                          : t('payroll.payments.batch.generate_pdf') }}
                      </button>
                      <button
                        v-if="batch.export_format === 'abo' && batch.currency_code === 'CZK'"
                        type="button" class="whitespace-nowrap"
                        data-test="batch-generate-pdf-qr"
                        :class="btnOutlineSm('neutral')"
                        :disabled="generatingBatchId !== null"
                        @click="generateExport(batch, 'pdf_qr')"
                      >
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                          <path :d="ICONS.qr" />
                        </svg>
                        {{ generatingBatchId === batch.id && generatingFormat === 'pdf_qr'
                          ? t('payroll.payments.batch.generating')
                          : t('payroll.payments.batch.generate_pdf_qr') }}
                      </button>
                      <button
                        v-if="canPayFromCash(batch)"
                        type="button"
                        class="whitespace-nowrap"
                        :class="btnFilledSm('success')"
                        data-test="batch-cash-payout"
                        @click="cashPayoutBatch = batch"
                      >
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                          <path :d="ICONS.coin" />
                        </svg>
                        {{ t('payroll.payments.cash_payout.action') }}
                      </button>
                      <template v-if="canChangeBatch(batch)">
                        <button
                          type="button"
                          class="whitespace-nowrap"
                          :class="btnOutlineSm('neutral')"
                          data-test="batch-change-date"
                          @click="openBatchChange(batch, 'reschedule')"
                        >
                          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path :d="ICONS.calendar" />
                          </svg>
                          {{ t('payroll.payments.batch.change_date') }}
                        </button>
                        <button
                          type="button"
                          class="whitespace-nowrap"
                          :class="btnOutlineSm('danger')"
                          data-test="batch-discard"
                          @click="openBatchChange(batch, 'discard')"
                        >
                          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path :d="ICONS.trash" />
                          </svg>
                          {{ t('payroll.payments.batch.discard') }}
                        </button>
                      </template>
                      <span
                        v-else-if="batch.settled_minor > 0"
                        class="text-xs text-neutral-500"
                        data-test="batch-settled-locked"
                      >{{ t('payroll.payments.batch.settled_locked') }}</span>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <section data-layout="batch-mobile" class="grid grid-cols-1 gap-3 md:hidden">
          <article
            v-for="batch in batches"
            :key="batch.id"
            class="rounded-xl border border-neutral-200 p-4 shadow-sm"
            :class="batch.discarded ? 'bg-neutral-50 text-neutral-500' : 'bg-surface'"
          >
            <div class="flex flex-wrap items-start justify-between gap-2">
              <div>
                <h2 class="font-semibold text-neutral-900">
                  {{ formatMoney(batch.declared_total_minor, batch.currency_code) }}
                </h2>
                <p class="mt-1 text-sm text-neutral-500">
                  {{ formatDate(batch.planned_payment_date) }} ·
                  {{ t('payroll.payments.batch.item_count', { count: batch.declared_item_count }, batch.declared_item_count) }}
                </p>
                <p
                  v-if="batch.discarded"
                  class="mt-1 w-fit rounded-full bg-neutral-200 px-2 py-0.5 text-xs font-medium text-neutral-700"
                >
                  {{ t('payroll.payments.batch.discarded_badge', { date: formatDate(batch.discarded_at) }) }}
                </p>
                <p
                  v-else-if="batch.payment_date_mode === 'earlier' && batch.default_payment_date"
                  class="mt-0.5 text-xs text-neutral-500"
                >
                  {{ t('payroll.payments.batch.mode_earlier', { date: formatDate(batch.default_payment_date) }) }}
                </p>
                <p
                  v-else-if="batch.payment_date_mode === 'later' && batch.default_payment_date"
                  class="mt-0.5 text-xs font-medium text-danger-700"
                >
                  {{ t('payroll.payments.batch.mode_later', { date: formatDate(batch.default_payment_date) }) }}
                </p>
                <p
                  v-else-if="batch.is_shifted && batch.statutory_due_on"
                  class="mt-0.5 text-xs text-neutral-500"
                >
                  {{ t('payroll.payments.batch.shifted_from_statutory', {
                    date: formatDate(batch.statutory_due_on),
                  }) }}
                </p>
              </div>
              <span
                class="rounded-full bg-payroll-50 px-2 py-1 text-xs font-medium text-payroll-700"
                data-test="batch-format"
              >
                {{ batchFormatLabel(batch) }}
              </span>
            </div>
            <div v-if="batch.exports.length" class="mt-4 space-y-3">
              <div v-for="file in batch.exports" :key="file.id" class="rounded-lg bg-neutral-50 p-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <div>
                    <p class="text-sm font-medium text-neutral-800">
                      {{ exportFileLabel(file) }}
                      ·
                      {{ t('payroll.payments.batch.revision', { revision: file.revision_no }) }}
                    </p>
                    <p class="mt-0.5 text-xs text-neutral-500">
                      {{ formatFileSize(file.size_bytes) }} · {{ formatDateTime(file.created_at) }}
                    </p>
                  </div>
                  <button
                    v-if="auth.canWrite('payroll.payments') && !batch.discarded"
                    type="button"
                    :class="btnOutlineSm('neutral')"
                    :disabled="downloadingExportId !== null"
                    @click="downloadExport(file)"
                  >
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                      <path :d="ICONS.download" />
                    </svg>
                    {{ t('payroll.payments.batch.download') }}
                  </button>
                  <button
                    v-if="auth.canWrite('payroll.payments') && !batch.discarded && isOutdatedExport(batch, file)"
                    type="button"
                    class="cursor-pointer rounded-md border border-danger-200 px-1.5 py-1 text-danger-600 hover:bg-danger-50 disabled:cursor-default disabled:opacity-50"
                    :disabled="hidingExportId !== null"
                    :title="t('payroll.payments.batch.hide_export_hint')"
                    :aria-label="t('payroll.payments.batch.hide_export_hint')"
                    @click="hideExport(file)"
                  >
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                      <path d="M6 6l12 12M18 6L6 18" stroke-linecap="round" />
                    </svg>
                  </button>
                </div>
              </div>
            </div>
            <p v-else class="mt-4 text-sm text-neutral-500">
              {{ batch.export_format === 'manual'
                ? t('payroll.payments.batch.manual')
                : t('payroll.payments.batch.no_export') }}
            </p>
            <div
              v-if="auth.canWrite('payroll.payments') && !batch.discarded"
              class="mt-4 flex flex-col gap-2"
            >
              <button
                v-if="batch.export_format !== 'manual'"
                type="button"
                class="cursor-pointer"
                :class="btnFilled('primary')"
                :disabled="generatingBatchId !== null"
                @click="generateExport(batch)"
              >
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path :d="ICONS.plus" />
                </svg>
                {{ generatingBatchId === batch.id && generatingFormat === null
                  ? t('payroll.payments.batch.generating')
                  : t('payroll.payments.batch.generate', {
                    format: bankFileLabel(batch),
                  }) }}
              </button>
              <button
                v-if="batch.export_format !== 'manual'"
                type="button"
                class="cursor-pointer"
                :class="btnOutline('neutral')"
                :disabled="generatingBatchId !== null"
                @click="generateExport(batch, 'pdf')"
              >
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path :d="ICONS.download" />
                </svg>
                {{ generatingBatchId === batch.id && generatingFormat === 'pdf'
                  ? t('payroll.payments.batch.generating')
                  : t('payroll.payments.batch.generate_pdf') }}
              </button>
              <button
                v-if="batch.export_format === 'abo' && batch.currency_code === 'CZK'"
                type="button"
                class="cursor-pointer whitespace-nowrap"
                :class="btnOutline('neutral')"
                :disabled="generatingBatchId !== null"
                @click="generateExport(batch, 'pdf_qr')"
              >
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path :d="ICONS.qr" />
                </svg>
                {{ generatingBatchId === batch.id && generatingFormat === 'pdf_qr'
                  ? t('payroll.payments.batch.generating')
                  : t('payroll.payments.batch.generate_pdf_qr') }}
              </button>
              <button
                v-if="canPayFromCash(batch)"
                type="button"
                class="whitespace-nowrap"
                :class="btnFilled('success')"
                data-test="batch-cash-payout"
                @click="cashPayoutBatch = batch"
              >
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path :d="ICONS.coin" />
                </svg>
                {{ t('payroll.payments.cash_payout.action') }}
              </button>
              <template v-if="canChangeBatch(batch)">
                <button
                  type="button"
                  :class="btnOutline('neutral')"
                  @click="openBatchChange(batch, 'reschedule')"
                >
                  <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path :d="ICONS.calendar" />
                  </svg>
                  {{ t('payroll.payments.batch.change_date') }}
                </button>
                <button
                  type="button"
                  :class="btnOutline('danger')"
                  @click="openBatchChange(batch, 'discard')"
                >
                  <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path :d="ICONS.trash" />
                  </svg>
                  {{ t('payroll.payments.batch.discard') }}
                </button>
              </template>
              <p
                v-else-if="batch.settled_minor > 0"
                class="text-xs text-neutral-500"
              >{{ t('payroll.payments.batch.settled_locked') }}</p>
            </div>
          </article>
        </section>
        <PayrollPaymentBatchChangeDialog
          v-if="batchChange"
          :batch="batchChange.batch"
          :mode="batchChange.mode"
          @close="batchChange = null"
          @discarded="onBatchDiscarded"
          @rescheduled="onBatchRescheduled"
        />
      </template>
    </template>

    <template v-else>
      <div v-if="loading" class="space-y-3">
        <div v-for="index in 3" :key="index" class="h-28 animate-pulse rounded-xl bg-neutral-100" />
      </div>
      <template v-else>
        <section class="rounded-xl border border-neutral-200 bg-surface p-5 shadow-sm">
          <h2 class="font-semibold text-neutral-900">
            {{ t('payroll.payments.settlements.title') }}
          </h2>
          <p class="mt-1 max-w-3xl text-sm text-neutral-600">
            {{ t('payroll.payments.settlements.foundation') }}
          </p>
        </section>

        <section
          v-if="auth.canWrite('payroll.payments')"
          class="grid grid-cols-1 gap-4 xl:grid-cols-2"
        >
          <form
            v-if="incomingLiabilities.length > 0"
            data-test="incoming-refund-form"
            class="rounded-xl border border-payroll-300 bg-surface p-5 shadow-sm xl:col-span-2"
            @submit.prevent="matchIncomingRefund"
          >
            <h2 class="font-semibold text-neutral-900">
              {{ t('payroll.payments.settlements.incoming_title') }}
            </h2>
            <p class="mt-1 max-w-3xl text-sm text-neutral-500">
              {{ t('payroll.payments.settlements.incoming_hint') }}
            </p>
            <div class="mt-5 grid grid-cols-1 gap-4 lg:grid-cols-2">
              <label class="block">
                <span class="mb-1 block text-sm font-medium text-neutral-700">
                  {{ t('payroll.payments.settlements.incoming_liability') }}
                </span>
                <SearchableSelect
                  v-model="selectedIncomingLiabilityId"
                  :options="incomingLiabilitySelectOptions"
                  :selected-option="selectedIncomingLiabilityOption"
                  accent="payroll"
                  :remote="incomingLiabilitiesTruncated"
                  :loading="incomingLiabilitySearching"
                  :truncated="incomingLiabilitiesTruncated && incomingLiabilitySearchTruncated"
                  :truncated-label="t('payroll.payments.settlements.options_truncated')"
                  :loading-label="t('common.loading')"
                  :placeholder="t('payroll.payments.settlements.select_incoming_liability')"
                  :no-results-label="t('payroll.payments.settlements.no_incoming_liabilities')"
                  @search="searchIncomingLiabilityOptions"
                />
              </label>
              <fieldset>
                <legend class="mb-1 block text-sm font-medium text-neutral-700">
                  {{ t('payroll.payments.settlements.incoming_evidence_kind') }}
                </legend>
                <div class="flex min-h-10 flex-wrap items-center gap-x-5 gap-y-2 rounded-md border border-neutral-300 px-3 py-2">
                  <label class="inline-flex items-center gap-2 text-sm text-neutral-800">
                    <input
                      v-model="incomingEvidenceKind"
                      type="radio"
                      value="bank"
                      class="text-payroll-600 focus:ring-payroll-500"
                    >
                    {{ t('payroll.payments.settlements.incoming_evidence_bank') }}
                  </label>
                  <label class="inline-flex items-center gap-2 text-sm text-neutral-800">
                    <input
                      v-model="incomingEvidenceKind"
                      type="radio"
                      value="cash"
                      class="text-payroll-600 focus:ring-payroll-500"
                    >
                    {{ t('payroll.payments.settlements.incoming_evidence_cash') }}
                  </label>
                </div>
              </fieldset>
              <label class="block">
                <span class="mb-1 block text-sm font-medium text-neutral-700">
                  {{ t('payroll.payments.settlements.incoming_evidence') }}
                </span>
                <SearchableSelect
                  v-model="selectedIncomingEvidence"
                  :options="incomingEvidenceSelectOptions"
                  :selected-option="selectedIncomingEvidenceOption"
                  accent="payroll"
                  :disabled="selectedIncomingLiability === null"
                  :remote="incomingEvidenceRemote"
                  :loading="incomingEvidenceSearching"
                  :truncated="incomingEvidenceRemote && incomingEvidenceSearchTruncated"
                  :truncated-label="t('payroll.payments.settlements.options_truncated')"
                  :loading-label="t('common.loading')"
                  :placeholder="t('payroll.payments.settlements.select_incoming_evidence')"
                  :no-results-label="t('payroll.payments.settlements.no_incoming_evidence')"
                  @search="searchIncomingEvidenceOptions"
                />
              </label>
              <label class="block">
                <span class="mb-1 block text-sm font-medium text-neutral-700">
                  {{ t('payroll.payments.settlements.incoming_amount') }}
                </span>
                <input
                  v-model="incomingAmount"
                  type="text"
                  inputmode="decimal"
                  class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm focus:border-payroll-500 focus:ring-payroll-500/20"
                  :placeholder="t('payroll.payments.settlements.amount_placeholder')"
                >
              </label>
              <label class="flex items-start gap-3 rounded-lg border border-warning-300 bg-warning-50 p-3 lg:col-span-2">
                <input
                  v-model="incomingConfirmed"
                  data-test="incoming-refund-confirmation"
                  type="checkbox"
                  class="mt-0.5 rounded border-neutral-300 text-payroll-600 focus:ring-payroll-500"
                >
                <span class="text-sm font-medium text-warning-900">
                  {{ t('payroll.payments.settlements.incoming_confirmation') }}
                </span>
              </label>
              <div class="flex flex-wrap items-center justify-between gap-3 lg:col-span-2">
                <p v-if="selectedIncomingLiability && incomingEvidenceCandidates.length === 0" class="text-sm text-warning-700">
                  {{ t('payroll.payments.settlements.no_incoming_compatible_evidence') }}
                </p>
                <span v-else />
                <button
                  type="submit"
                  :class="btnFilled('success')"
                  :disabled="!canMatchIncoming || matchingIncoming"
                >
                  <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path :d="ICONS.check" />
                  </svg>
                  {{ matchingIncoming
                    ? t('payroll.payments.settlements.incoming_matching')
                    : t('payroll.payments.settlements.incoming_match') }}
                </button>
              </div>
            </div>
          </form>

          <p
            v-if="allocations.length === 0"
            data-test="settlements-all-matched"
            class="rounded-xl border border-neutral-200 bg-surface p-5 text-sm text-neutral-600 shadow-sm"
          >
            {{ t('payroll.payments.settlements.all_matched') }}
          </p>
          <form
            v-else
            data-test="payment-match-form"
            class="rounded-xl border border-neutral-200 bg-surface p-5 shadow-sm"
            @submit.prevent="matchPayment"
          >
            <h2 class="font-semibold text-neutral-900">
              {{ t('payroll.payments.settlements.new_match') }}
            </h2>
            <p class="mt-1 text-sm text-neutral-500">
              {{ t('payroll.payments.settlements.new_match_hint') }}
            </p>
            <div class="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-2">
              <label class="block sm:col-span-2">
                <span class="mb-1 block text-sm font-medium text-neutral-700">
                  {{ t('payroll.payments.settlements.allocation') }}
                </span>
                <SearchableSelect
                  v-model="selectedAllocationId"
                  :options="allocationSelectOptions"
                  accent="payroll"
                  :remote="allocationsTruncated"
                  :loading="allocationSearching"
                  :truncated="allocationsTruncated && allocationSearchTruncated"
                  :truncated-label="t('payroll.payments.settlements.options_truncated')"
                  :loading-label="t('common.loading')"
                  :placeholder="t('payroll.payments.settlements.select_allocation')"
                  :no-results-label="t('payroll.payments.settlements.no_allocations')"
                  @search="searchAllocationOptions"
                />
              </label>
              <label class="block sm:col-span-2">
                <span class="mb-1 block text-sm font-medium text-neutral-700">
                  {{ t('payroll.payments.settlements.evidence') }}
                </span>
                <SearchableSelect
                  v-model="selectedMatchEvidence"
                  :options="matchEvidenceSelectOptions"
                  accent="payroll"
                  :remote="matchEvidenceRemote"
                  :loading="matchEvidenceSearching"
                  :truncated="matchEvidenceRemote && matchEvidenceSearchTruncated"
                  :truncated-label="t('payroll.payments.settlements.options_truncated')"
                  :loading-label="t('common.loading')"
                  :placeholder="t('payroll.payments.settlements.select_evidence')"
                  :no-results-label="t('payroll.payments.settlements.no_evidence')"
                  @search="searchMatchEvidenceOptions"
                />
              </label>
              <label class="block">
                <span class="mb-1 block text-sm font-medium text-neutral-700">
                  {{ t('payroll.payments.settlements.match_amount') }}
                </span>
                <input
                  v-model="matchAmount"
                  type="text"
                  inputmode="decimal"
                  class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm focus:border-payroll-500 focus:ring-payroll-500/20"
                  :placeholder="t('payroll.payments.settlements.amount_placeholder')"
                >
              </label>
              <div class="flex items-end">
                <button
                  type="submit"
                  class="cursor-pointer w-full sm:w-auto"
                  :class="btnFilled('success')"
                  :disabled="!canMatch || matching"
                >
                  <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path :d="ICONS.check" />
                  </svg>
                  {{ matching
                    ? t('payroll.payments.settlements.matching')
                    : t('payroll.payments.settlements.match') }}
                </button>
              </div>
            </div>
            <p v-if="selectedAllocation && matchEvidenceCandidates.length === 0" class="mt-3 text-sm text-warning-700">
              {{ t('payroll.payments.settlements.no_compatible_evidence') }}
            </p>
          </form>

          <form
            v-if="reversibleMatches.length > 0"
            data-test="payment-reversal-form"
            class="rounded-xl border border-neutral-200 bg-surface p-5 shadow-sm"
            @submit.prevent="reversePayment"
          >
            <h2 class="font-semibold text-neutral-900">
              {{ t('payroll.payments.settlements.new_reversal') }}
            </h2>
            <p class="mt-1 text-sm text-neutral-500">
              {{ t('payroll.payments.settlements.new_reversal_hint') }}
            </p>
            <div class="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-2">
              <label class="block sm:col-span-2">
                <span class="mb-1 block text-sm font-medium text-neutral-700">
                  {{ t('payroll.payments.settlements.source_match') }}
                </span>
                <SearchableSelect
                  v-model="selectedSourceMatchId"
                  :options="sourceMatchSelectOptions"
                  accent="payroll"
                  :placeholder="t('payroll.payments.settlements.select_source_match')"
                  :no-results-label="t('payroll.payments.settlements.no_reversible_matches')"
                />
              </label>
              <label class="block sm:col-span-2">
                <span class="mb-1 block text-sm font-medium text-neutral-700">
                  {{ t('payroll.payments.settlements.reversal_evidence') }}
                </span>
                <SearchableSelect
                  v-model="selectedReversalEvidence"
                  :options="reversalEvidenceSelectOptions"
                  accent="payroll"
                  :remote="reversalEvidenceRemote"
                  :loading="reversalEvidenceSearching"
                  :truncated="reversalEvidenceRemote && reversalEvidenceSearchTruncated"
                  :truncated-label="t('payroll.payments.settlements.options_truncated')"
                  :loading-label="t('common.loading')"
                  :placeholder="t('payroll.payments.settlements.select_reversal_evidence')"
                  :no-results-label="t('payroll.payments.settlements.no_reversal_evidence')"
                  @search="searchReversalEvidenceOptions"
                />
              </label>
              <label class="block">
                <span class="mb-1 block text-sm font-medium text-neutral-700">
                  {{ t('payroll.payments.settlements.reversal_amount') }}
                </span>
                <input
                  v-model="reversalAmount"
                  type="text"
                  inputmode="decimal"
                  class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm focus:border-payroll-500 focus:ring-payroll-500/20"
                  :placeholder="t('payroll.payments.settlements.amount_placeholder')"
                >
              </label>
              <div class="flex items-end">
                <button
                  type="submit"
                  class="cursor-pointer w-full sm:w-auto"
                  :class="btnFilled('warning')"
                  :disabled="!canReverse || reversing"
                >
                  <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path :d="ICONS.cycle" />
                  </svg>
                  {{ reversing
                    ? t('payroll.payments.settlements.reversing')
                    : t('payroll.payments.settlements.reverse') }}
                </button>
              </div>
            </div>
            <p v-if="selectedSourceMatch && reversalEvidenceCandidates.length === 0" class="mt-3 text-sm text-warning-700">
              {{ selectedSourceMatch.evidence_kind === 'cash'
                ? t('payroll.payments.settlements.cash_reversal_hint')
                : t('payroll.payments.settlements.no_reversal_evidence') }}
            </p>
          </form>
        </section>

        <section class="rounded-xl border border-neutral-200 bg-surface p-5 shadow-sm">
          <h2 class="font-semibold text-neutral-900">
            {{ t('payroll.payments.settlements.history') }}
          </h2>
          <p v-if="paymentMatches.length === 0" class="mt-4 text-sm text-neutral-500">
            {{ t('payroll.payments.settlements.empty_history') }}
          </p>
          <div v-else class="mt-4 grid grid-cols-1 gap-3 lg:grid-cols-2">
            <article
              v-for="event in paymentMatches"
              :key="event.id"
              class="rounded-lg border border-neutral-200 p-4"
            >
              <div class="flex flex-wrap items-start justify-between gap-2">
                <div class="min-w-0">
                  <h3 class="truncate font-medium text-neutral-900">
                    {{ recipientName(event) }}
                  </h3>
                  <p class="mt-1 text-sm text-neutral-500">
                    {{ kindLabel(event.liability_kind) }} ·
                    {{ formatDate(event.actual_payment_date) }}
                  </p>
                </div>
                <span
                  class="rounded-full px-2 py-1 text-xs font-medium"
                  :class="event.event_kind === 'matched'
                    ? 'bg-success-50 text-success-700'
                    : 'bg-warning-50 text-warning-700'"
                >
                  {{ t(`payroll.payments.settlements.event.${event.event_kind}`) }}
                </span>
              </div>
              <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
                <div>
                  <dt class="text-xs text-neutral-500">
                    {{ t('payroll.payments.amount') }}
                  </dt>
                  <dd class="mt-0.5 font-semibold text-neutral-900">
                    {{ formatMoney(event.amount_minor, event.evidence_currency_code) }}
                  </dd>
                </div>
                <div>
                  <dt class="text-xs text-neutral-500">
                    {{ t('payroll.payments.settlements.evidence') }}
                  </dt>
                  <dd class="mt-0.5 text-neutral-800">
                    {{ t(`payroll.payments.settlements.evidence_kind.${event.evidence_kind}`) }}
                  </dd>
                </div>
                <div class="col-span-2">
                  <dt class="text-xs text-neutral-500">
                    {{ t('payroll.payments.settlements.posting_title') }}
                  </dt>
                  <dd class="mt-0.5 flex flex-wrap items-center gap-2">
                    <span
                      class="rounded-full px-2 py-1 text-xs font-medium"
                      :class="postingChipClass(event.posting_status)"
                      :data-test="`payment-posting-${event.id}`"
                    >
                      {{ postingLabel(event.posting_status) }}
                    </span>
                    <div
                      v-if="event.posting_status === 'skipped' && event.posting_skipped_reason"
                      class="text-xs text-neutral-600"
                    >
                      {{ postingReasonLabel(event.posting_skipped_reason) }}
                      <RouterLink v-if="postingReasonUnknown(event.posting_skipped_reason)" to="/admin/support" :class="[btnOutline('neutral'), 'mt-1']">
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.help" /></svg>
                        {{ t('nav.support') }}
                      </RouterLink>
                      <details v-if="postingReasonUnknown(event.posting_skipped_reason)" class="mt-1">
                        <summary class="cursor-pointer">{{ t('payroll.payments.preparation.technical_details') }}</summary>
                        <span class="break-words font-mono">{{ event.posting_skipped_reason }}</span>
                      </details>
                    </div>
                  </dd>
                </div>
              </dl>
              <button
                v-if="auth.canWrite('payroll.payments') && event.event_kind === 'matched' && event.reversible_minor === event.amount_minor"
                type="button"
                :class="[btnOutlineSm('danger'), 'mt-4 whitespace-nowrap']"
                data-test="payment-unmatch-action"
                @click="openUnmatch(event)"
              >
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path :d="ICONS.uturn" />
                </svg>
                {{ t('payroll.payments.settlements.unmatch') }}
              </button>
            </article>
          </div>
          <PaginationBar
            v-if="paymentMatches.length"
            class="mt-4"
            :page="matchPage"
            :per-page="matchPageSize"
            :total="matchTotal"
            @update:page="goToMatchPage"
          />
        </section>
      </template>
    </template>
    <PayrollCashPayoutDialog
      v-if="cashPayoutBatch"
      :batch="cashPayoutBatch"
      @close="cashPayoutBatch = null"
      @paid="load"
    />
    <Modal
      v-if="unmatchTarget"
      :title="t('payroll.payments.settlements.unmatch')"
      width-class="max-w-md"
      @close="!unmatching && (unmatchTarget = null)"
    >
      <form data-test="payment-unmatch-form" class="space-y-4" @submit.prevent="unmatchPayment">
        <p class="text-sm">{{ t('payroll.payments.settlements.unmatch_hint') }}</p>
        <label class="block text-sm">
          <span class="mb-1 block font-medium">{{ t('payroll.payments.settlements.unmatch_reason') }}</span>
          <textarea v-model="unmatchReason" class="input w-full" rows="3" maxlength="500" required />
        </label>
        <p v-if="unmatchError" role="alert" class="text-sm text-danger-700">{{ unmatchError }}</p>
        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="unmatching" @click="unmatchTarget = null">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.x" />
            </svg>
            {{ t('common.cancel') }}
          </button>
          <button type="submit" class="whitespace-nowrap" :class="btnFilled('danger')" :disabled="unmatching || !unmatchReason.trim()">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.uturn" />
            </svg>
            {{ t('payroll.payments.settlements.unmatch') }}
          </button>
        </div>
      </form>
    </Modal>
  </div>
</template>
