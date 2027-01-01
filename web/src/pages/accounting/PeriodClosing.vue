<script setup lang="ts">
import AiAssistantContextButton from '@/components/ai/AiAssistantContextButton.vue'
import { requestSupplierId } from '@/workspace/supplierContext'
import { ref, computed, onActivated, onMounted, reactive, watch, useId, nextTick } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, RouterLink, type RouteLocationRaw } from 'vue-router'
import { accountingApi, postingErrorI18nKey, type ChartAccount } from '@/api/accounting'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { assessmentCheckRefused } from '@/components/accounting/nonprofitTax/nonprofitTaxSteps'
import { ASSESSMENT_REFUSED_CODES } from '@/components/accounting/nonprofitDppo/nonprofitDppoNextStep'
import { PENDING_RESULT_CODE } from '@/utils/resultDecisionLink'
import { useRejectedFields } from '@/composables/useRejectedFields'
import { useReturnRefresh } from '@/composables/useReturnRefresh'
import {
  closingApi,
  type ClosingState,
  type ClosingStep,
  type ClosingStepKey,
  type PrecheckItem,
  type FxPreview,
  type FxUnprovenDocument,
  type FxSettlementDecision,
  type AssistedEntryRef,
  type EstimatesSuggest,
  type EstimateSuggestItem,
  type LegalProvisionSection,
  type ProvisionsPreview,
  type IncomeTaxPreview,
  type PartnerShareInput,
  type ProfitDistribution500Preview as ProfitDistributionPreview,
  type ProfitDistribution504Preview,
  type ProfitDistributionAllocation,
  type SmallAssetAccrualPreview,
  type SmallAssetAccrualMode,
  type PrepaidExpenseAccrualPreview,
  type DeferredRevenueAccrualPreview,
  type StockTotals,
  type StockTotalsGroup,
  type StockWarning,
} from '@/api/closing'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { formatMoney, formatDate } from '@/composables/useFormat'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import CheckFindings from '@/components/accounting/CheckFindings.vue'
import PriorPeriodStrayHint from '@/components/accounting/PriorPeriodStrayHint.vue'
import AccrualAgendaCheckValue from '@/components/accounting/AccrualAgendaCheckValue.vue'
import ClosingEntriesMisclassified from '@/components/accounting/ClosingEntriesMisclassified.vue'
import AccrualClosingBlock from '@/components/accounting/AccrualClosingBlock.vue'
import FxSettlementWarnings from '@/components/accounting/FxSettlementWarnings.vue'
import FxSaldoDetails from '@/components/accounting/FxSaldoDetails.vue'
import FxUnprovenDocuments from '@/components/accounting/FxUnprovenDocuments.vue'
import FxSettlementDecisionList from '@/components/accounting/FxSettlementDecisionList.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import DateInput from '@/components/ui/DateInput.vue'
import TabIcon from '@/components/ui/TabIcon.vue'
import TaxAmountInput from '@/components/tax/TaxAmountInput.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import ResultDecision504 from '@/components/accounting/ResultDecision504.vue'
import DeferredTax504Panel from '@/components/accounting/DeferredTax504Panel.vue'
import DeferredTax500Panel from '@/components/accounting/DeferredTax500Panel.vue'
import PartnerSharePanel from '@/components/accounting/PartnerSharePanel.vue'
import AssetReserve504 from '@/components/accounting/AssetReserve504.vue'
import LegalProvisions504 from '@/components/accounting/LegalProvisions504.vue'
import FxRevaluation504 from '@/components/accounting/FxRevaluation504.vue'
import FxBalanceDayRateNotice from '@/components/accounting/FxBalanceDayRateNotice.vue'
import StockClosingTasks from './StockClosingTasks.vue'
import StockValuationMethodBadge from '@/components/stock/StockValuationMethodBadge.vue'
import { codeLabel } from '@/utils/codeLabel'
import { accountingPeriodStatusClass, fiscalPeriodLabel, fiscalPeriodYear } from '@/utils/accountingPeriod'

const { t } = useI18n()
const route = useRoute()
const auth = useAuthStore()
const toast = useToast()
const pageId = useId()

const periodId = Number(route.params.id)

const BASE_STEP_ORDER: ClosingStepKey[] = [
  'precheck', 'depreciation', 'fx_revaluation', 'estimates', 'deferrals', 'provisions', 'income_tax', 'deferred_tax', 'stock', 'close_books', 'open_next',
]

const state = ref<ClosingState | null>(null)
// Pořadí kroků určuje server (u 504 jde krok Zásoby před daň); výchozí pořadí jen dokud stav nedorazí.
const stepOrder = computed<ClosingStepKey[]>(() => state.value?.step_order ?? BASE_STEP_ORDER)
const loading = ref(false)
const busy = ref(false)
const selected = ref<ClosingStepKey>('precheck')
const accounts = ref<ChartAccount[]>([])

const rowVersion = computed(() => state.value?.period.row_version ?? 0)

const stepsByKey = computed<Record<string, ClosingStep | undefined>>(() => {
  const m: Record<string, ClosingStep | undefined> = {}
  for (const s of state.value?.steps ?? []) m[s.step_key] = s
  return m
})

function step(key: ClosingStepKey): ClosingStep | undefined {
  return stepsByKey.value[key]
}

const closeBooksPayload = computed(() => step('close_books')?.payload ?? null)
const openNextPayload = computed(() => step('open_next')?.payload ?? null)

// ── Krok zásob (SKLAD §3.4) — data z payloadu kroku (backend nemá GET náhled;
//    „náhled" = idempotentní přepočet přes runStep 'stock', re-run = rewrite). ──
const stockPayload = computed(() => step('stock')?.payload ?? null)
const stockTotals = computed<StockTotals | null>(() => stockPayload.value?.totals ?? null)
const stockEntryIds = computed<Record<string, number>>(() => stockPayload.value?.entry_ids ?? {})
const stockWarnings = computed<StockWarning[]>(() => stockPayload.value?.warnings ?? [])
function stockGroupSum(g?: StockTotalsGroup): number {
  return g ? (g.material ?? 0) + (g.goods ?? 0) + (g.product ?? 0) : 0
}
const stockClosingTotal = computed(() => stockGroupSum(stockTotals.value?.closing))
const stockShortageTotal = computed(() => stockGroupSum(stockTotals.value?.shortage))
const stockSurplusTotal = computed(() => stockGroupSum(stockTotals.value?.surplus))
const stockNetDiff = computed(() => stockSurplusTotal.value - stockShortageTotal.value)

/**
 * Kroky, které v tomhle období nedávají smysl (firma bez odpisovaného majetku,
 * firma bez skladu v podvojném účetnictví). Server je nevyžaduje k uzavření knih
 * (viz preCloseStepKeys → stock_step_required / depreciation_step_required); UI je
 * nesmí nabízet k potvrzení, jinak by uživatel „přeskakoval" krok, který nemá co
 * dělat — a skip se v auditní stopě čte jako rozhodnutí, ne jako „nebylo co dělat".
 *
 * Krok `stock` (SKLAD §3.4, uzávěrka způsobem B) se řeší jako plná karta mezi daní
 * z příjmů a uzavřením knih: je-li sklad vypnutý (stock_step_required=false), zobrazí
 * se jako netýkající se / auto-skipped a uzavření knih neblokuje — analogicky odpisům.
 */
const depreciationRequired = computed(() => state.value?.depreciation_step_required !== false)
const methodA = computed(() => state.value?.stock_method === 'A')
const stockRequired = computed(() => state.value?.stock_step_required !== false)
// Uzávěrka zásob je v pořadí až za daní z příjmů, ale mění náklady (způsob B odúčtuje
// konečný stav z 501/504) — dokud neproběhla, je dopočtený základ daně předběžný.
const stockStepPending = computed(() => stockRequired.value && step('stock')?.status === 'pending')
function stepApplicable(key: ClosingStepKey): boolean {
  if (key === 'depreciation') return depreciationRequired.value
  if (key === 'stock') return stockRequired.value
  return true
}

async function load() {
  loading.value = true
  try {
    state.value = await closingApi.state(periodId)
    // Předvyber první nehotový krok — nerelevantní kroky přeskoč.
    const firstPending = stepOrder.value.find(
      k => stepApplicable(k) && (stepsByKey.value[k]?.status ?? 'pending') === 'pending',
    )
    if (firstPending && (stepsByKey.value[selected.value]?.status ?? 'pending') !== 'pending') {
      selected.value = firstPending
    }
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  await load()
  try { accounts.value = await accountingApi.listAccounts() } catch { accounts.value = [] }
  // Proklik z přiznání nebo připravenosti DPPO (resultDecisionLink): kartu rozhodnutí rovnou otevřít a ukázat.
  // Jen dokud je rok cílem rozhodnutí; schválený rok by nabídl rozhodnutí o svém vlastním výsledku.
  if (route.query?.decision === '1' && state.value && auth.canWrite('accounting.periods.close')) {
    if (canResolvePendingResult.value) await revealProfitDistribution()
    else decisionTargetClosed.value = true
  }
})

onActivated(() => { if (state.value?.stock_method === 'A') void load() })
// Důvod, proč návrh daně nejde spočítat, se opravuje na jiné stránce: po návratu už nemusí platit.
useReturnRefresh(() => { if (!busy.value && incomeTaxPreview.value?.suggested_unavailable) void loadIncomeTax(true, true) })

function handleApiError(e: any) {
  const status = e?.response?.status
  const code = e?.response?.data?.error?.code
  const stockFinding = ['stock_reconciliation_failed', 'stock_review_required', 'stock_review_stale', 'stock_allowance_review_required', 'stock_allowance_review_stale'].includes(code)
  if (code === 'version_conflict' || (status === 409 && !code)) {
    toast.error(t('accounting.closing.errors.version_conflict'))
    load()
    return
  }
  const key = `accounting.closing.errors.${code}`
  const localized = code ? t(key) : ''
  toast.error(localized && localized !== key
    ? localized
    : (e?.response?.data?.error?.message || t('common.error')))
  // Ostatní odmítnutí 409 mají vlastní důvod; stav se načte znovu, protože se od zobrazení změnil.
  if (status === 409 && !stockFinding) load()
  // Nález zásob se řeší v kroku Zásoby (kontrola, poznámka, opakování), tak ho rovnou otevřeme.
  if (stockFinding && stockRequired.value) selected.value = 'stock'
}

/** Vyplněné číslo: `v-model.number` nechá z vymazaného pole '', které by `Number()` změnil na 0. */
function filledNumber(value: unknown): boolean {
  return value !== null && value !== undefined && value !== '' && Number.isFinite(Number(value))
}

async function mutate(fn: () => Promise<unknown>, successMsg?: string) {
  busy.value = true
  try {
    const result = await fn()
    if (successMsg) toast.success(successMsg)
    // Systémový přepočet nahrazuje zápisy a jejich okruhy párování uvolní (server je spočítá).
    const released = Number((result as { released_pairings?: unknown } | null)?.released_pairings ?? 0)
    if (released > 0) toast.warning(t('accounting.closing.pairings_released', { count: released }))
    await load()
    return true
  } catch (e: any) {
    handleApiError(e)
    return false
  } finally {
    busy.value = false
  }
}

// ── Start / abort ──────────────────────────────────────────────────────────
const acquisitionPrecheck = computed(() => state.value?.stock_acquisition_precheck)
const acquisitionBlocked = computed(() => Boolean(acquisitionPrecheck.value?.import_running
  || Object.keys(acquisitionPrecheck.value?.pending ?? {}).length))
const acquisitionNeedsReview = computed(() => !acquisitionPrecheck.value?.import_running
  && (acquisitionBlocked.value || acquisitionPrecheck.value?.review_required))
const acquisitionHasDebit = computed(() => Object.values(acquisitionPrecheck.value?.pending ?? {}).some(balance => balance > 0))
const canSeeAcquisitionSources = computed(() => auth.canRead('stock') && auth.canRead('purchase_invoices') && auth.canRead('accounting'))
const canEnableSettlements = computed(() => auth.hasCommercialFeatures && !auth.isClientRole
  && auth.canRead('stock') && auth.canRead('accounting') && auth.canWrite('stock') && auth.canWrite('accounting') && auth.canWrite('settings.company.write'))
const stockReportLink = computed<RouteLocationRaw>(() => ({
  name: 'stock-reports',
  query: { reconciliation: state.value?.period.ends_on, accounting_tab: 'reconciliation' },
}))
const stockTaxLink = computed<RouteLocationRaw>(() => ({
  name: 'stock-reports',
  query: { accounting_tab: 'tax', reconciliation: state.value?.period.ends_on, tax_from: state.value?.period.starts_on },
}))
function acquisitionLink(section: 'sources' | 'cases'): RouteLocationRaw {
  return {
    name: 'stock-reports',
    query: { reconciliation: state.value?.period.ends_on, accounting_tab: 'reconciliation', reconciliation_section: section },
  }
}
async function startClosing() {
  let code = ''
  const ok = await mutate(() => closingApi.start(periodId, rowVersion.value).catch((e) => { code = apiErrorCode(e); throw e }), t('accounting.closing.started'))
  // Nevypořádaný loňský výsledek řeší karta rozhodnutí pod průvodcem: rovnou ji otevřeme a ukážeme.
  if (!ok && code === 'profit_not_distributed') await revealProfitDistribution()
  if (!ok && code === 'stock_acquisition_precheck') await load()
}
function abortClosing() {
  if (!confirm(t(state.value?.stock_method === 'A' ? 'accounting.closing.abort_stock_confirm' : 'accounting.closing.abort_confirm'))) return
  mutate(() => closingApi.abort(periodId, rowVersion.value), t('accounting.closing.aborted'))
}

// ── Precheck ───────────────────────────────────────────────────────────────
const precheckSnapshot = computed<PrecheckItem[]>(() => {
  const p = step('precheck')?.payload
  if (!p) return []
  if (Array.isArray(p)) return p as unknown as PrecheckItem[]
  return p.checks ?? []
})

/**
 * Řádky kontrol počítané živě. Snímek kroku je auditní záznam z okamžiku spuštění, kdežto
 * popup nálezů čte vždy aktuální data. Ze snímku by řádek hlásil „9 nálezů" a popup žádný,
 * snímek navíc neobsahuje kontroly přidané později. Bez živých dat zůstává snímek.
 */
const liveChecks = ref<PrecheckItem[] | null>(null)
const liveChecksLoading = ref(false)
let liveChecksRequest = 0

async function loadLiveChecks() {
  const request = ++liveChecksRequest
  liveChecksLoading.value = true
  try {
    const result = await closingApi.monthlyCheck(periodId)
    if (request === liveChecksRequest) liveChecks.value = result.checks
  } catch {
    if (request === liveChecksRequest) liveChecks.value = null
  } finally {
    if (request === liveChecksRequest) liveChecksLoading.value = false
  }
}

watch([selected, state], () => {
  if (selected.value === 'precheck' && step('precheck')?.status === 'done') void loadLiveChecks()
})

const precheckItems = computed<PrecheckItem[]>(() => liveChecks.value ?? precheckSnapshot.value)

// Uložený precheck snímek zastaral (BE porovná živé error-kontroly proti snímku).
// Typicky po uzavření předchozího období: staré červené chyby už neplatí.
// Živé řádky zastarat nemohou.
const precheckStale = computed(() => liveChecks.value === null && (state.value?.precheck_stale ?? false))

// Blokují jen SKUTEČNĚ NEsplněné (ok=false) error kontroly — ne error-severity kontrola,
// která prošla (např. u prvního období „předchozí období není uzavřené" = ok, není žádné).
// Zastaralý snímek neblokuje — jeho chyby už nemusí platit; vyzveme k re-runu.
const precheckHasErrors = computed(() =>
  !precheckStale.value && precheckItems.value.some(c => !c.ok && c.severity === 'error'))

/**
 * Proč nejde uzavřít knihy. Blokující nálezy jsou vidět jen v kroku 1, takže bez tohohle
 * shrnutí zůstane u kroku 9 jen zašedlé tlačítko bez vysvětlení.
 */
const closeBlockedReason = computed<string | null>(() => {
  if (!state.value || busy.value) return null
  if (!isClosing.value) return t('accounting.closing.close.blocked_not_closing')
  const failing = precheckItems.value.filter(c => !c.ok && c.severity === 'error')
  if (!precheckStale.value && failing.length) {
    return t('accounting.closing.close.blocked_precheck', {
      checks: failing.map(c => checkLabel(c.key)).join(', '),
    })
  }
  if (incomeTaxStale.value) return t('accounting.closing.close.blocked_income_tax_stale')
  const blockers = state.value.close_blockers ?? []
  if (blockers.includes('closing_taken_over_residual')) {
    return t('accounting.closing.close.blocked_taken_over_residual', {
      accounts: (state.value.taken_over_residual_accounts ?? []).slice(0, 5).join(', '),
    })
  }
  if (blockers.includes('partner_share_stale')) return t('accounting.closing.close.blocked_partner_share_stale')
  if (blockers.includes('inventory_unresolved')) {
    return t('accounting.closing.close.blocked_precheck', { checks: checkLabel('inventory_unresolved') })
  }
  if (blockers.length) {
    return t('accounting.closing.close.blocked_assessment', { items: blockers.map(k => checkLabel(k)).join(', ') })
  }
  if (!(state.value.can_close ?? true)) return t('accounting.closing.close.blocked_steps')
  return null
})

/** Daň z příjmů označená k přepočtu po vrácení kroku, který mění výsledek hospodaření. */
const incomeTaxStale = computed(() => state.value?.income_tax_stale ?? null)
const incomeTaxStaleSteps = computed(() =>
  (incomeTaxStale.value?.caused_by ?? []).map(k => t(`accounting.closing.steps.${k}.title`)).join(', '))

function runPrecheck() {
  mutate(() => closingApi.runStep(periodId, 'precheck', { row_version: rowVersion.value }),
    t('accounting.closing.precheck_done'))
}

function checkLabel(key: string): string {
  const k = `accounting.closing.checks.${key}`
  const v = t(k)
  return v === k ? key : v
}

function checkValue(value: unknown): string {
  if (value === null || value === undefined) return ''
  if (typeof value === 'number') return formatMoney(value)
  if (typeof value === 'string') return value
  // Objekty už sem nepatří — ty renderuje CheckFindings podle tvaru dat. Zbytek je
  // pojistka, aby se sem případná neznámá hodnota nedostala jako „[object Object]".
  return JSON.stringify(value)
}

/**
 * CSV export nálezů kontroly. Precheck běží nad CELÝM obdobím, takže se rozsah
 * nepředává — endpoint si default (celé období) dosadí sám.
 */
function checkExportUrl(key: string): string | undefined {
  if (!periodId) return undefined
  const sid = requestSupplierId()
  const q = sid ? `?supplier_id=${encodeURIComponent(sid)}` : ''
  return `/api/accounting/periods/${periodId}/checks/${key}/export${q}`
}

// Proklikávací výsledky prechecku: kontroly nezaúčtovaných dokladů nesou
// { count, ids } — místo syrového JSON renderujeme odkazy na doklad i do
// seznamu předfiltrovaného na nezaúčtované (booked=0), viz A5 auditu.
const DOC_CHECK_LIST: Record<string, RouteLocationRaw> = {
  unposted_invoices:  { path: '/invoices', query: { booked: '0', year: 'all' } },
  unposted_purchases: { path: '/purchase-invoices', query: { booked: '0' } },
  attachment_vat_period: { name: 'scan-attach', hash: '#attachment-discrepancies' },
  attachment_mismatch: { name: 'scan-attach', hash: '#attachment-discrepancies' },
  asset_sale_without_derecognition: { name: 'accounting-internal-documents' },
}

/** Následující období: po rozdělení účetního roku 2026/2, jinak další rok. */
const nextPeriodLabel = computed(() => fiscalPeriodLabel(state.value?.next_period?.fiscal_year ?? fiscalPeriodYear(state.value?.period.fiscal_year ?? 0) + 1))

function docListLink(key: string): RouteLocationRaw | null {
  // Karty v konceptu s převzatými odpisy: seznam s hromadným zařazením za rok období.
  if (key === 'draft_assets_551') {
    const year = state.value?.period?.fiscal_year
    return { name: 'accounting-assets', query: { status: 'taken_over_draft', ...(year ? { taken_over_year: String(year) } : {}) } }
  }
  return DOC_CHECK_LIST[key] ?? null
}

function severityClass(sev: string): string {
  if (sev === 'error') return 'bg-danger-50 text-danger-600'
  if (sev === 'warning') return 'bg-warning-50 text-warning-600'
  return 'bg-neutral-100 text-neutral-500'
}

// ── Checklist kroky (depreciation / estimates / deferrals confirm & skip) ──
const stepNote = reactive<Record<string, string>>({ depreciation: '', estimates: '', deferrals: '' })

function confirmStep(key: ClosingStepKey, status: 'done' | 'skipped') {
  const note = stepNote[key]?.trim()
  mutate(() => closingApi.runStep(periodId, key, {
    row_version: rowVersion.value,
    status,
    ...(note ? { note } : {}),
  }), t('common.saved'))
}

// ── Odpisy roku (krok 2) ───────────────────────────────────────────────────
const bookingDepreciation = ref(false)

async function bookDepreciation() {
  bookingDepreciation.value = true
  try {
    const r = await closingApi.bookDepreciation(periodId)
    // Chyby nesou strojový kód — přeložíme ho a pojmenujeme dotčené karty, ať uživatel
    // nemusí hádat, proč se nezaúčtovalo (dřív se ukazoval jen počet).
    if (r.errors?.length) {
      const byCode = new Map<string, number[]>()
      for (const e of r.errors) byCode.set(e.code, [...(byCode.get(e.code) ?? []), e.asset_id])
      const detail = [...byCode.entries()]
        .map(([code, ids]) => `${t(postingErrorI18nKey(code))} (#${ids.join(', #')})`)
        .join(' ')
      toast.warning(`${t('accounting.assets.book.result_with_errors', {
        booked: r.booked, skipped: r.skipped, errors: r.errors.length,
      })} ${detail}`)
    } else {
      toast.success(t('accounting.assets.book.result', { booked: r.booked, skipped: r.skipped }))
    }
    if (r.accounting_skipped === 'closing_taken_over') toast.info(t('accounting.assets.book.closing_taken_over'))
    await load()
  } catch (e: any) {
    toast.error(apiErrorMessage(e))
  } finally {
    bookingDepreciation.value = false
  }
}

// ── Kurzové rozdíly ────────────────────────────────────────────────────────
const fxPreview = ref<FxPreview | null>(null)
const fxLedgerSections = computed(() => [
  { title: 'ledger_section', lines: fxPreview.value?.ledger?.lines ?? [] },
  { title: 'other_items_section', lines: fxPreview.value?.other_items?.lines ?? [] },
].filter(section => section.lines.length > 0))
const fxLoading = ref(false)
// Kurz ČNB k rozvahovému dni ještě nevyhlášený: zaúčtovat jde jen s odůvodněním (server ho vyžaduje).
const fxStaleReason = ref('')
const fxStaleRates = computed(() => (fxPreview.value?.rate_info ?? []).filter(r => r.stale))
const fxBookBlocked = computed(() => fxStaleRates.value.length > 0 && fxStaleReason.value.trim().length < 10)
const fxError = ref<string | null>(null)
// Doklady, které přecenění zastavily (422 fx_settlement_unproven), a rozhodnutí účetní o nich.
const fxUnproven = ref<FxUnprovenDocument[] | null>(null)
const fxDecisions = ref<FxSettlementDecision[]>([])
const canDecideFx = computed(() => !!state.value
  && ['open', 'closing'].includes(state.value.period.status)
  && step('fx_revaluation')?.status !== 'done'
  && auth.canWrite('accounting.periods.close'))
async function loadFxDecisions() {
  try {
    fxDecisions.value = await closingApi.fxDecisions(periodId)
  } catch {
    fxDecisions.value = []
  }
}
interface BankRowForm { account_code: string; currency_code: string; foreign_balance: number | null }
const bankRows = ref<BankRowForm[]>([])
const fxLoaded = ref(false)

/** Rozepsaný řádek se nesmí tiše vynechat ani odeslat s nulovým zůstatkem (přecenění by účet odepsalo). */
function bankRowsComplete(): boolean {
  const complete = bankRows.value.every(r => {
    const filled = [!!r.account_code.trim(), !!r.currency_code.trim(), filledNumber(r.foreign_balance)]
    return filled.every(Boolean) || !filled.some(Boolean)
  })
  if (!complete) toast.warning(t('accounting.closing.fx.bank_row_incomplete'))
  return complete
}

function validBankRows() {
  return bankRows.value
    .filter(r => r.account_code.trim() && r.currency_code.trim() && filledNumber(r.foreign_balance))
    .map(r => ({
      account_code: r.account_code.trim(),
      currency_code: r.currency_code.trim().toUpperCase(),
      foreign_balance: Number(r.foreign_balance),
    }))
}

async function loadFxPreview(withRows: boolean) {
  if (state.value?.accounting_framework === 'cz_504') return
  if (withRows && !bankRowsComplete()) return
  fxLoading.value = true
  loadFxDecisions()
  try {
    fxPreview.value = await closingApi.fxPreview(periodId, withRows ? validBankRows() : undefined)
    fxUnproven.value = null
    if (!withRows) {
      const lines = fxPreview.value.bank?.lines ?? []
      if (lines.length) {
        bankRows.value = lines.map(l => ({
          account_code: l.account_code ?? '',
          currency_code: l.currency_code ?? '',
          foreign_balance: l.foreign_balance ?? null,
        }))
      } else {
        // R10b poloautomat: předvyplnit návrhy devizových zůstatků z deníku k D —
        // account_code je rovnou účet osnovy, uživatel jen zkontroluje/upraví.
        bankRows.value = (fxPreview.value.proposals ?? [])
          .filter(p => p.currency_code && p.currency_code !== 'CZK')
          .map(p => ({
            account_code: p.account_code,
            currency_code: p.currency_code,
            foreign_balance: p.foreign_balance,
          }))
      }
    }
    fxLoaded.value = true
    fxError.value = null
  } catch (e: any) {
    // Bez náhledu je panel prázdný, důvod proto musí zůstat vidět i po zmizení hlášky.
    fxError.value = e?.response?.data?.error?.message ?? null
    const unproven = e?.response?.data?.error?.code === 'fx_settlement_unproven' ? e.response.data.error.details?.documents : null
    if (Array.isArray(unproven)) {
      // Seznam s nápravou nahradí náhled; hláška by jen opakovala to, co je v panelu.
      fxUnproven.value = unproven
      fxPreview.value = null
    } else {
      fxUnproven.value = null
      handleApiError(e)
    }
  } finally {
    fxLoading.value = false
  }
}

watch(selected, (k) => {
  if (k !== 'fx_revaluation' || fxLoaded.value) return
  const st = step('fx_revaluation')?.status ?? 'pending'
  if (state.value?.period.status === 'closing' || st !== 'pending') {
    loadFxPreview(false)
  }
})

function addBankRow() {
  bankRows.value.push({ account_code: '', currency_code: '', foreign_balance: null })
}
function removeBankRow(i: number) {
  bankRows.value.splice(i, 1)
}

function bookFx() {
  if (!bankRowsComplete()) return
  mutate(() => closingApi.runStep(periodId, 'fx_revaluation', {
    row_version: rowVersion.value,
    bank_rows: validBankRows(),
    ...(fxStaleRates.value.length ? { stale_rate_reason: fxStaleReason.value.trim() } : {}),
  }), t('accounting.closing.fx.booked')).then(() => { fxStaleReason.value = ''; return loadFxPreview(true) })
}

function revertFx() {
  if (!confirm(t('accounting.closing.revert.confirm'))) return
  mutate(() => closingApi.revertStep(periodId, 'fx_revaluation', rowVersion.value),
    t('accounting.closing.revert.done'))
}

// ── Asistent dohadů / časového rozlišení ───────────────────────────────────
const ASSIST_RULES: Record<'estimates' | 'deferrals', string[]> = {
  estimates: ['estimate.asset', 'estimate.liability'],
  deferrals: [
    'accrual.prepaid.expense',
    'accrual.accrued.expense',
    'accrual.deferred.revenue',
    'accrual.accrued.revenue',
    'accrual.small_asset.defer',
  ],
}

const assistForm = reactive({
  rule_key: '',
  amount: null as number | null,
  description: '',
  counter_account: '',
})

function ruleLabel(ruleKey: string): string {
  const k = `accounting.closing.assist.rules.${ruleKey.replace(/\./g, '_')}`
  const v = t(k)
  return v === k ? ruleKey : v
}

const pickableAccounts = computed(() =>
  accounts.value.filter(a => a.is_active).sort((a, b) => a.account_code.localeCompare(b.account_code)),
)

function createAssisted(stepKey: 'estimates' | 'deferrals') {
  if (!assistForm.rule_key || !(Number(assistForm.amount) > 0) || !assistForm.description.trim()) {
    toast.warning(t('accounting.closing.assist.fields_required'))
    return
  }
  mutate(() => closingApi.createEntry(periodId, {
    row_version: rowVersion.value,
    step: stepKey,
    rule_key: assistForm.rule_key,
    amount: Number(assistForm.amount),
    description: assistForm.description.trim(),
    ...(assistForm.counter_account.trim() ? { counter_account: assistForm.counter_account.trim() } : {}),
  }), t('accounting.closing.assist.created')).then(ok => {
    if (ok) Object.assign(assistForm, { rule_key: '', amount: null, description: '', counter_account: '' })
  })
}

function assistedEntries(stepKey: ClosingStepKey): AssistedEntryRef[] {
  // `Array.isArray`, ne `?? []`: krok s prázdným payloadem přišel z backendu jako `[]`
  // a `[].entries` není `undefined`, ale zděděná `Array.prototype.entries` — nullish
  // operátor ji propustil a `.map()` pak shodil celou stránku uzávěrky na bílo.
  const raw = step(stepKey)?.payload?.entries
  if (!Array.isArray(raw)) return []
  // Backend ukládá klíč entry_id (ClosingService::createAssistedEntry) — sjednotit na id.
  return raw.map(e => (typeof e === 'number'
    ? { id: e }
    : { ...e, id: e.entry_id ?? e.id }))
}

function reverseAssisted(entryId: number) {
  if (!confirm(t('accounting.closing.assist.reverse_confirm', { id: entryId }))) return
  mutate(() => closingApi.reverseEntry(periodId, entryId, rowVersion.value),
    t('accounting.closing.assist.reversed'))
}

// ── §DM / Task 11: časové rozlišení drobného majetku (381 = volitelná politika) ──
const saAccrualPreview = ref<SmallAssetAccrualPreview | null>(null)
const saAccrualLoading = ref(false)
const saAccrualForm = reactive<{ mode: SmallAssetAccrualMode; pct: number | null; materiality_limit: number | null }>({ mode: 'none', pct: 50, materiality_limit: null })

// Task 14: fromSaved=true → náhled se zeptá bez režimu, backend dosadí uloženou
// účetní politiku firmy (small_asset_accrual_mode/pct) a formulář se z ní předvyplní.
// Ruční přepočet (tlačítko) posílá režim z formuláře.
async function loadSmallAssetAccrual(fromSaved = false) {
  saAccrualLoading.value = true
  try {
    const p = await closingApi.smallAssetAccrualPreview(
      periodId,
      fromSaved ? undefined : saAccrualForm.mode,
      fromSaved ? undefined : (saAccrualForm.mode === 'flat_pct' ? saAccrualForm.pct : undefined),
      fromSaved ? undefined : (saAccrualForm.mode === 'flat_pct' ? saAccrualForm.materiality_limit : undefined),
    )
    saAccrualPreview.value = p
    saAccrualForm.mode = p.mode
    if (p.pct != null) saAccrualForm.pct = p.pct
    if (p.materiality?.limit != null) saAccrualForm.materiality_limit = p.materiality.limit
  } catch (e: any) {
    toast.error(apiErrorMessage(e, t('accounting.closing.small_asset.load_failed')))
  } finally {
    saAccrualLoading.value = false
  }
}

function runSmallAssetAccrual() {
  if (saAccrualForm.mode === 'flat_pct' && !(filledNumber(saAccrualForm.pct) && Number(saAccrualForm.pct) >= 0 && Number(saAccrualForm.pct) <= 100)) {
    toast.warning(t('accounting.closing.small_asset.pct_invalid'))
    return
  }
  if (saAccrualForm.mode === 'flat_pct' && !(Number(saAccrualForm.materiality_limit) > 0)) {
    toast.warning(t('accounting.closing.small_asset.materiality_required'))
    return
  }
  mutate(() => closingApi.runStep(periodId, 'deferrals', {
    row_version: rowVersion.value,
    small_asset_accrual: {
      mode: saAccrualForm.mode,
      ...(saAccrualForm.mode === 'flat_pct' ? { pct: Number(saAccrualForm.pct), materiality_limit: Number(saAccrualForm.materiality_limit) } : {}),
    },
  }), t('accounting.closing.small_asset.posted')).then(ok => {
    if (ok) loadSmallAssetAccrual()
  })
}

// ── §DČR / Task 12: časové rozlišení nákladů příštích období (381 z označených faktur) ──
const peAccrualPreview = ref<PrepaidExpenseAccrualPreview | null>(null)
const peAccrualLoading = ref(false)

async function loadPrepaidExpenseAccrual() {
  peAccrualLoading.value = true
  try {
    peAccrualPreview.value = await closingApi.prepaidExpenseAccrualPreview(periodId)
  } catch (e: any) {
    toast.error(apiErrorMessage(e, t('accounting.closing.prepaid_expense.load_failed')))
  } finally {
    peAccrualLoading.value = false
  }
}

function runPrepaidExpenseAccrual() {
  mutate(() => closingApi.runStep(periodId, 'deferrals', {
    row_version: rowVersion.value,
    prepaid_expense_accrual: true,
  }), t('accounting.closing.prepaid_expense.posted')).then(ok => {
    if (ok) loadPrepaidExpenseAccrual()
  })
}

// ── Časové rozlišení výnosů příštích období (384 z označených vydaných faktur) ──
const drAccrualPreview = ref<DeferredRevenueAccrualPreview | null>(null)
const drAccrualLoading = ref(false)

async function loadDeferredRevenueAccrual() {
  drAccrualLoading.value = true
  try {
    drAccrualPreview.value = await closingApi.deferredRevenueAccrualPreview(periodId)
  } catch (e: any) {
    toast.error(apiErrorMessage(e, t('accounting.closing.deferred_revenue.load_failed')))
  } finally {
    drAccrualLoading.value = false
  }
}

function runDeferredRevenueAccrual() {
  mutate(() => closingApi.runStep(periodId, 'deferrals', {
    row_version: rowVersion.value,
    deferred_revenue_accrual: true,
  }), t('accounting.closing.deferred_revenue.posted')).then(ok => {
    if (ok) loadDeferredRevenueAccrual()
  })
}

// ── K10: návrh dohadných položek pasivních (389) ───────────────────────────
const estimatesSuggest = ref<EstimatesSuggest | null>(null)
const estimatesSuggestLoading = ref(false)

async function loadEstimatesSuggest() {
  estimatesSuggestLoading.value = true
  try {
    estimatesSuggest.value = await closingApi.estimatesSuggest(periodId)
  } catch (e: any) {
    handleApiError(e)
  } finally {
    estimatesSuggestLoading.value = false
  }
}

// Předvyplní asistentský formulář z návrhu — účetní částku/protiúčet upraví a potvrdí.
function applyEstimateSuggestion(it: EstimateSuggestItem) {
  Object.assign(assistForm, {
    rule_key: it.rule_key,
    amount: it.suggested_amount,
    description: it.description,
    counter_account: it.counter_account ?? '',
  })
}

// ── D9: opravné položky k pohledávkám ──────────────────────────────────────
const provisionsPreview = ref<ProvisionsPreview | null>(null)
const provisionsLoading = ref(false)
const provisionsPage = ref(1)
/** Nové načtení vykreslí pole znovu, jinak by v nich zůstal nečitelný text, který už stránka nehlídá. */
const provisionsLoads = ref(0)
const provisionsBaseline = ref('{}')
/** Paragrafy zákona o rezervách, které mají v tabulce C DPPO vlastní řádek. */
const LEGAL_SECTIONS = ['8', '8a', '8b', '8c'] as const

const provisionInputs = reactive<Record<number, { legal: number | null; acct: number | null; section: LegalProvisionSection }>>({})

const unreadableProvisions = reactive(new Set<string>())
const provisionsDirty = computed(() => unreadableProvisions.size > 0 || JSON.stringify(provisionInputs) !== provisionsBaseline.value)
const provisionItems = () => (provisionsPreview.value?.items ?? []).map(it => ({
  invoice_id: it.invoice_id,
  document_no: it.document_no,
  legal_amount: provisionInputs[it.invoice_id]?.legal || 0,
  acct_amount: provisionInputs[it.invoice_id]?.acct || 0,
  legal_section: provisionInputs[it.invoice_id]?.section ?? null,
}))
const { rejectFields: rejectProvisions, rejectedError: provisionRejected, clearRejected: clearProvisionsRejected } = useRejectedFields(() => ({ items: provisionItems() }))
/** Nečitelné číslo prohlížeč vydá za prázdné pole; nula by zaúčtovanou opravnou položku zrušila. */
function provisionAmount(index: number, field: 'legal_amount' | 'acct_amount') {
  const path = `items.${index}.${field}`
  return {
    error: unreadableProvisions.has(path) ? t('accounting.closing.provisions.not_number') : provisionRejected(path),
    onUnreadable: (unreadable: boolean) => { unreadableProvisions[unreadable ? 'add' : 'delete'](path) },
  }
}

async function loadProvisions(page = provisionsPage.value) {
  provisionsLoading.value = true
  try {
    const p = await closingApi.provisionsPreview(periodId, page)
    provisionsPage.value = p.pagination.page
    provisionsPreview.value = p
    for (const key of Object.keys(provisionInputs)) delete provisionInputs[Number(key)]
    for (const it of p.items) {
      provisionInputs[it.invoice_id] = {
        legal: it.existing ? it.existing.legal_amount : it.suggested_legal_amount,
        acct: it.existing ? it.existing.acct_amount : it.suggested_acct_amount,
        // Už zaúčtovaná volba účetní má přednost před návrhem systému.
        section: it.existing?.legal_section ?? it.legal_section ?? null,
      }
    }
    provisionsBaseline.value = JSON.stringify(provisionInputs)
    provisionsLoads.value++
    unreadableProvisions.clear()
    clearProvisionsRejected()
  } catch (e: any) {
    handleApiError(e)
  } finally {
    provisionsLoading.value = false
  }
}

function runProvisions() {
  if (unreadableProvisions.size) {
    toast.error(t('accounting.closing.provisions.not_booked'))
    return
  }
  const items = provisionItems()
  clearProvisionsRejected()
  mutate(() => closingApi.runStep(periodId, 'provisions', { row_version: rowVersion.value, items, partial: true }).catch((e) => { rejectProvisions(e); throw e }),
    t('accounting.closing.provisions.booked')).then(ok => { if (ok) loadProvisions() })
}

// ── D11: splatná daň z příjmů (591/341) ────────────────────────────────────
const incomeTaxPreview = ref<IncomeTaxPreview | null>(null)
/**
 * Odmítnutí daňového posouzení, o kterém průvodce už ví; kvůli odkazu se nic nenačítá. Uložený snímek kontrol
 * nerozhoduje, posouzení se potvrzuje i mění po něm. Bez živých kontrol platí aktuální blokace uzavření.
 */
const assessmentRefused = computed(() => ASSESSMENT_REFUSED_CODES.includes(incomeTaxPreview.value?.suggested_unavailable?.code ?? '')
  || (liveChecks.value ? liveChecks.value.some(c => c.key === 'nonprofit_tax_assessment' && !c.ok && assessmentCheckRefused(c.value))
    : state.value?.close_blockers?.includes('nonprofit_tax_assessment') === true))
/** Důvody, které řeší oprava podkladů nebo (nové) potvrzení daňového posouzení; u ostatních `nonprofit_*` by taková rada nepomohla. */
const assessmentHintCodes = ['nonprofit_dppo_sources_incomplete', 'nonprofit_dppo_assessment_required', 'nonprofit_dppo_j6_receipt_invalid']
const incomeTaxAmount = ref<number | null>(null)
const incomeTaxActivity = ref<'main' | 'economic' | null>(null)
const incomeTaxReturnRoute = (year: number, source?: IncomeTaxPreview['suggested_inputs']) => ({ name: 'reports-income-tax', query: { year: String(year), type: 'po',
  ...(source && source.variant !== 'radne' ? { variant: source.variant, ...(source.variant === 'dodatecne' ? { seq: String(source.variant_seq) } : {}) } : {}), tab: 'upravy' } })
/** Daň je v roce zaúčtovaná jiným zápisem než průvodcem (ruční zápis, převzatá uzávěrka). */
const incomeTaxBookedOutside = computed(() => Math.abs(incomeTaxPreview.value?.booked_outside_wizard ?? 0) >= 0.005)
/** Účetní potvrdila, že zápisy mimo průvodce jsou daň minulých let (dodatečné přiznání, rozdíl odhadu). */
const incomeTaxPriorYear = ref(false)
/** Nový předpis daně: ne u FO, ne v roce s převzatou uzávěrkou a ne přes daň zaúčtovanou jinde
 *  (leda jde o daň minulých let, kterou účetní výslovně potvrdila). */
const canBookIncomeTax = computed(() => incomeTaxPreview.value?.applicable !== false
  && !incomeTaxPreview.value?.closing_taken_over && (!incomeTaxBookedOutside.value || incomeTaxPriorYear.value))

/** Potvrdí daň zaúčtovanou mimo průvodce (status done bez částky), nový zápis nevznikne. */
function confirmIncomeTaxBooked() {
  const note = stepNote.income_tax?.trim()
  mutate(() => closingApi.runStep(periodId, 'income_tax', {
    row_version: rowVersion.value, status: 'done', ...(note ? { note } : {}),
  }), t('common.saved')).then(ok => { if (ok) loadIncomeTax() })
}

async function onResultDecisionUpdated() {
  await load()
  if (incomeTaxPreview.value) await loadIncomeTax(true)
}

let incomeTaxRequest = 0
let incomeTaxLoading = 0
/** `background` = obnova bez akce uživatele: chybu nehlásí, platí dál poslední načtený návrh. */
async function loadIncomeTax(preserveEdits = false, background = false) {
  // Načtení vyvolané uživatelem obnova na pozadí nesmí zneplatnit.
  if (background && incomeTaxLoading > 0) return
  const request = ++incomeTaxRequest
  incomeTaxLoading++
  try {
    const p = await closingApi.incomeTaxPreview(periodId)
    if (request !== incomeTaxRequest) return
    const previous = incomeTaxPreview.value
    if (!preserveEdits || incomeTaxAmount.value === (previous?.existing_amount ?? previous?.suggested_amount ?? null)) {
      incomeTaxAmount.value = p.existing_amount ?? p.suggested_amount ?? null
    }
    if (!preserveEdits || incomeTaxActivity.value === (previous?.existing_activity ?? null)) {
      incomeTaxActivity.value = p.existing_activity ?? null
    }
    incomeTaxPreview.value = p
  } catch (e: any) {
    if (!background && request === incomeTaxRequest) handleApiError(e)
  } finally {
    incomeTaxLoading--
  }
}

function bookIncomeTax() {
  if (!(Number(incomeTaxAmount.value) > 0)) {
    toast.warning(t('accounting.closing.income_tax.amount_required'))
    return
  }
  if (incomeTaxPreview.value?.activity_required && !incomeTaxActivity.value) {
    toast.warning(t('accounting.closing.income_tax.activity_required'))
    return
  }
  mutate(() => closingApi.runStep(periodId, 'income_tax', {
    row_version: rowVersion.value, amount: Number(incomeTaxAmount.value),
    ...(incomeTaxPreview.value?.activity_required ? { activity: incomeTaxActivity.value } : {}),
    ...(incomeTaxBookedOutside.value && incomeTaxPriorYear.value ? { prior_year_outside: true } : {}),
  }),
    t('accounting.closing.income_tax.booked')).then(ok => { if (ok) loadIncomeTax() })
}

watch(selected, (k) => {
  if (k === 'provisions' && state.value?.accounting_framework !== 'cz_504' && !provisionsPreview.value) loadProvisions()
  if (k === 'income_tax' && !incomeTaxPreview.value) loadIncomeTax()
  if (k === 'deferrals' && !peAccrualPreview.value) loadPrepaidExpenseAccrual()
  if (k === 'deferrals' && !drAccrualPreview.value) loadDeferredRevenueAccrual()
  // Task 14: předvyplň účetní politiku rozlišení drobného majetku z uloženého nastavení firmy.
  if (k === 'deferrals' && !saAccrualPreview.value) loadSmallAssetAccrual(true)
})

// ── D10: rozdělení výsledku hospodaření (431 → 428/429/364…) ────────────────
const showProfitDistribution = ref(false)
const pdPreview = ref<ProfitDistributionPreview | null>(null)
const pd504Preview = ref<ProfitDistribution504Preview | null>(null)
const pdAllocations = ref<ProfitDistributionAllocation[]>([])
const pdDecisionDate = ref('')
const pdWithholdingRate = ref(0.15)

const pdSum = computed(() => pdAllocations.value.reduce((s, a) => s + (Number(a.amount) || 0), 0))
const pdRemaining = computed(() => Math.abs(pdPreview.value?.available_profit ?? 0) - pdSum.value)

const profitDistributionCard = ref<HTMLElement | null>(null)
// Proč rozhodnutí teď zapsat nejde (předchozí rok není schválený, výsledek přišel převodem rámce); zůstává na kartě, toast by zmizel.
const pdBlocked = ref<{ message: string; label: string; to: RouteLocationRaw } | null>(null)
// Proklik z přiznání do roku, který už cílem rozhodnutí být nemůže. Platí stav při příchodu: kdo rozhodnutí
// zapíše a rok pak uzavře, výtku vidět nemá.
const decisionTargetClosed = ref(false)
const canResolvePendingResult = computed(() => ['open', 'closing'].includes(state.value?.period.status ?? '')
  && auth.canWrite('accounting.periods.close'))
async function revealProfitDistribution() {
  if (!showProfitDistribution.value) await openProfitDistribution()
  await nextTick()
  profitDistributionCard.value?.scrollIntoView?.({ behavior: 'smooth', block: 'start' })
}

async function openProfitDistribution() {
  showProfitDistribution.value = true
  pdBlocked.value = null
  try {
    const preview = await closingApi.profitDistributionPreview(periodId)
    if (preview.accounting_framework === 'cz_504') {
      pd504Preview.value = preview
      pdPreview.value = null
      return
    }
    pd504Preview.value = null
    pdPreview.value = preview
    pdWithholdingRate.value = pdPreview.value.withholding_rate
    if (!pdAllocations.value.length) {
      pdAllocations.value = [{ account_code: pdPreview.value.is_loss ? '429' : '428', amount: 0, kind: pdPreview.value.is_loss ? 'loss_coverage' : 'retained' }]
    }
  } catch (e: any) {
    const code = apiErrorCode(e)
    if (code === 'profit_distribution_requires_approved_period') {
      pdBlocked.value = { message: apiErrorMessage(e), label: t('accounting.closing.profit_distribution.open_periods'), to: { name: 'accounting-periods' } }
    } else if (code === 'accounting_framework_transition_not_supported') {
      pdBlocked.value = { message: t('accounting.closing.profit_distribution.after_conversion'), label: t('accounting.closing.profit_distribution.open_conversion'), to: { name: 'accounting-framework-conversion' } }
    } else handleApiError(e)
    showProfitDistribution.value = false
  }
}

function addAllocation() {
  pdAllocations.value.push({ account_code: '', amount: 0, kind: 'retained' })
}
function removeAllocation(i: number) {
  pdAllocations.value.splice(i, 1)
}

function runProfitDistribution() {
  if (!pdDecisionDate.value) {
    toast.warning(t('accounting.closing.profit_distribution.date_required'))
    return
  }
  if (!filledNumber(pdWithholdingRate.value) || Number(pdWithholdingRate.value) < 0 || Number(pdWithholdingRate.value) > 1) {
    toast.warning(t('accounting.closing.profit_distribution.rate_invalid'))
    return
  }
  mutate(() => closingApi.profitDistribution(periodId, {
    decision_date: pdDecisionDate.value,
    target_row_version: pdPreview.value?.target_period.row_version ?? 0,
    allocations: pdAllocations.value
      .filter(a => a.account_code.trim() && Number(a.amount) > 0)
      .map(a => ({ account_code: a.account_code.trim(), amount: Number(a.amount), kind: a.kind })),
    withholding_rate: Number(pdWithholdingRate.value),
  }), t('accounting.closing.profit_distribution.booked')).then(ok => { if (ok) openProfitDistribution() })
}

function revertProfitDistribution() {
  if (!confirm(t('accounting.closing.revert.confirm'))) return
  mutate(() => closingApi.profitDistributionRevert(periodId, pdPreview.value?.target_period.row_version ?? 0),
    t('accounting.closing.revert.done')).then(ok => { if (ok) openProfitDistribution() })
}

// ── Krok zásob (uzávěrka způsobem B) ───────────────────────────────────────
// Zaúčtování/přepočet konečného stavu zásob k rozvahovému dni. Idempotentní
// (re-run = in-place rewrite), takže tlačítko slouží i jako „přepočítat náhled".
// Spouští se VÝHRADNĚ akcí uživatele (žádné auto-run).
const stockReview = ref('')
// Při opakované kontrole (změněné podklady) nabídneme poslední uloženou poznámku k úpravě.
watch(() => stockPayload.value?.review_note, note => {
  if (note && !stockReview.value) stockReview.value = String(note)
}, { immediate: true })
function bookStock() {
  mutate(() => closingApi.runStep(periodId, 'stock', {
    row_version: rowVersion.value, ...(methodA.value ? { note: stockReview.value.trim() } : {}),
  }),
    methodA.value ? t('stock.perpetual.posted') : t('accounting.closing.stock.posted'))
}
function revertStock() {
  if (!confirm(t('accounting.closing.revert.confirm'))) return
  mutate(() => closingApi.revertStep(periodId, 'stock', rowVersion.value),
    t('accounting.closing.revert.done'))
}

// ── Uzavření knih / otevření nového roku ───────────────────────────────────
const showCloseConfirm = ref(false)
const showOpenConfirm = ref(false)
// EP-10b: override nezaúčtovaných dokladů — dialog s doloženým důvodem, jen s oprávněním.
const showUnpostedOverride = ref(false)
const overrideReason = ref('')
const unpostedMessage = ref('')

async function closeBooks(override = false) {
  showCloseConfirm.value = false
  busy.value = true
  try {
    await closingApi.close(periodId, rowVersion.value,
      override ? { override_unposted: true, override_reason: overrideReason.value.trim() } : undefined)
    toast.success(t('accounting.closing.close.done'))
    showUnpostedOverride.value = false
    overrideReason.value = ''
    await load()
  } catch (e: any) {
    if (e?.response?.data?.error?.code === 'unposted_documents_block') {
      // Dialog nabídne cestu k zaúčtování dokladů a override jen s oprávněním.
      unpostedMessage.value = e?.response?.data?.error?.message ?? ''
      showUnpostedOverride.value = true
    } else {
      handleApiError(e)
    }
  } finally {
    busy.value = false
  }
}

function openNext() {
  showOpenConfirm.value = false
  mutate(() => closingApi.openNext(periodId, rowVersion.value), t('accounting.closing.open.done'))
}

// Převzaté počáteční stavy dalšího roku (převod dat / ruční otevírací rozvaha): při shodě
// krok zápis převezme, při rozdílu jde dál jen výslovnou náhradou s důvodem.
const openingTakeover = computed(() => state.value?.opening_takeover ?? null)
const showReplaceOpening = ref(false)
const replaceOpeningReason = ref('')

function takeOverOpening() {
  mutate(() => closingApi.openNext(periodId, rowVersion.value), t('accounting.closing.open.done'))
}

function replaceTakenOverOpening() {
  const reason = replaceOpeningReason.value.trim()
  mutate(() => closingApi.openNext(periodId, rowVersion.value, { replace_taken_over_opening: true, replace_reason: reason }),
    t('accounting.closing.open.done')).then(ok => {
    if (ok) {
      showReplaceOpening.value = false
      replaceOpeningReason.value = ''
    }
  })
}

function takeoverBadge(status: string): string {
  if (status === 'match') return 'bg-success-50 text-success-600'
  if (status === 'mismatch') return 'bg-danger-50 text-danger-600'
  if (status === 'unavailable') return 'bg-warning-50 text-warning-600'
  return 'bg-neutral-100 text-neutral-500'
}

/** Převod podílu (v.o.s., k.s.) brání uzavření knih: krok čeká, nebo už neodpovídá výsledku. */
const partnerShareBlocksClose = computed(() => !!state.value?.partnership && isClosing.value
  && ((state.value.close_blockers ?? []).includes('partner_share_stale') || step('partner_share')?.status === 'pending'))

const closeBlockedByAssessment = computed(() => state.value?.accounting_framework === 'cz_504' && auth.can('accounting')
  && ((state.value.close_blockers ?? []).includes('nonprofit_tax_assessment')
    || (!precheckStale.value && precheckItems.value.some(c => c.key === 'nonprofit_tax_assessment' && !c.ok))))

/** Krok průvodce, ve kterém se blokátor uzavření knih řeší: z hlášky se tam jde jedním klikem. */
const closeBlockedStep = computed<ClosingStepKey | null>(() => {
  if (!state.value || !isClosing.value) return null
  if (!precheckStale.value && precheckItems.value.some(c => !c.ok && c.severity === 'error' && c.key !== 'nonprofit_tax_assessment')) return 'precheck'
  if (incomeTaxStale.value) return 'income_tax'
  if (partnerShareBlocksClose.value) return 'partner_share'
  if ((state.value.close_blockers ?? []).includes('deferred_tax_assessment')) return 'deferred_tax'
  return stepOrder.value.find(key => !['deferred_tax', 'close_books', 'open_next'].includes(key)
    && stepApplicable(key) && step(key)?.status === 'pending') ?? null
})

function bookPartnerShare(partners: PartnerShareInput[]) {
  mutate(() => closingApi.runStep(periodId, 'partner_share', { row_version: rowVersion.value, partners }),
    t('accounting.closing.partner_share.booked'))
}

function bookDeferredTax(body: { amount: number; reason?: string; prudence_confirmed?: boolean }) {
  mutate(() => closingApi.runStep(periodId, 'deferred_tax', { row_version: rowVersion.value, ...body }),
    t('accounting.closing.deferred_tax500.booked'))
}

function revertStep(key: ClosingStepKey) {
  if (!confirm(t('accounting.closing.revert.confirm'))) return
  mutate(() => closingApi.revertStep(periodId, key, rowVersion.value), t('accounting.closing.revert.done'))
}

// ── UI helpery ─────────────────────────────────────────────────────────────
function statusLabel(status: string): string {
  return codeLabel(t, 'accounting.closing.status', status)
}
function statusBadge(status: string): string {
  return accountingPeriodStatusClass(status)
}
function stepIcon(key: ClosingStepKey): string {
  if (!stepApplicable(key)) return '–'
  const st = step(key)?.status ?? 'pending'
  if (st === 'done') return '✓'
  if (st === 'skipped') return '–'
  return String(stepOrder.value.indexOf(key) + 1)
}
function stepIconClass(key: ClosingStepKey): string {
  if (!stepApplicable(key)) return 'bg-neutral-100 text-neutral-400'
  const st = step(key)?.status ?? 'pending'
  if (st === 'done') return 'bg-success-50 text-success-600'
  if (st === 'skipped') return 'bg-neutral-100 text-neutral-400'
  return 'bg-neutral-100 text-neutral-500'
}

const isClosing = computed(() => state.value?.period.status === 'closing')
// Past #37: „Otevřít nový rok" jde i nad schváleným (approved) obdobím — je to technický
// přenos zůstatků do N+1, do knih schváleného období nezasahuje. Serverová brána is
// state.can_open_next; tady jen povolíme oba stavy pro disabled tlačítka.
const canOpenNextStage = computed(() => ['closed', 'reviewed', 'approved'].includes(state.value?.period.status ?? ''))
</script>

<template>
  <div>
    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
      <div>
        <h1 class="text-2xl font-semibold">{{ t('accounting.closing.title') }}</h1>
        <p v-if="state" class="text-sm text-neutral-500 mt-0.5">
          {{ fiscalPeriodLabel(state.period.fiscal_year) }} · {{ formatDate(state.period.starts_on) }} – {{ formatDate(state.period.ends_on) }}
          <span class="text-xs px-2 py-0.5 rounded font-medium ml-2" :class="statusBadge(state.period.status)">
            {{ statusLabel(state.period.status) }}
          </span>
          <span v-if="closeBooksPayload?.profit !== undefined" class="ml-2">
            {{ t('accounting.closing.close.profit') }}:
            <strong class="font-mono">{{ formatMoney(closeBooksPayload.profit) }}</strong>
          </span>
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <AiAssistantContextButton v-if="state && auth.canRead('accounting')" :context="{ kind: 'closing', period_id: state.period.id,
          date_from: state.period.starts_on, date_to: state.period.ends_on, intent: 'diagnose' }" />
        <RouterLink to="/accounting/periods" class="text-sm text-neutral-500 hover:text-neutral-700">
          {{ t('common.back') }}
        </RouterLink>
        <RouterLink v-if="state?.accounting_framework === 'cz_504' && auth.can('accounting')"
          data-test="tax-assessment-link" :to="{ name: 'accounting-nonprofit-tax', params: { id: periodId }, query: assessmentRefused ? { verify: '1' } : {} }" :class="btnOutline('neutral')">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path :d="ICONS.chart" /></svg>
          {{ t('nonprofitTax.title') }}
        </RouterLink>
        <RouterLink v-if="auth.can('accounting')" :to="{ name: 'accounting-statement-notes', params: { id: periodId } }"
          :class="btnOutline('neutral')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
          {{ t('accounting.statement_notes.title') }}
        </RouterLink>
        <RouterLink v-if="auth.can('reports.export')" :to="{ name: 'accounting-closing-package', params: { id: periodId } }"
          :class="btnOutline('neutral')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
          {{ t('accounting.closing_package.open_link') }}
        </RouterLink>
        <button v-if="state?.period.status === 'open' && (state?.can_start ?? true) && auth.canWrite('accounting.periods.close')"
          @click="startClosing" :disabled="busy || acquisitionBlocked" :class="btnFilled('primary')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.play" /></svg>
          {{ t('accounting.closing.start') }}
        </button>
        <button v-if="isClosing && auth.canWrite('accounting.periods.close')" @click="abortClosing" :disabled="busy || (methodA && state?.can_abort === false)" :class="btnOutline('danger')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
          {{ t('accounting.closing.abort') }}
        </button>
      </div>
    </div>

    <section v-if="acquisitionPrecheck && state" class="mb-4 space-y-2 rounded-lg border border-neutral-200 bg-surface px-4 py-3 text-sm"
      data-test="closing-stock-preflight">
      <h2 class="font-medium">{{ t('accounting.closing.stock_preflight.title') }}</h2>
      <p v-if="acquisitionPrecheck.import_running" role="status">{{ t('accounting.closing.stock_preflight.import_running') }}</p>
      <template v-else>
        <h3 v-if="acquisitionNeedsReview" class="font-medium" :class="acquisitionBlocked ? 'text-danger-700' : 'text-warning-800'">
          {{ t(acquisitionBlocked ? 'accounting.closing.stock_preflight.start_blocked' : 'accounting.closing.stock_preflight.note') }}
        </h3>
        <p v-if="acquisitionNeedsReview" class="text-warning-800">
          {{ t(acquisitionBlocked ? 'accounting.closing.stock_preflight.balance' : 'accounting.closing.stock_preflight.offset') }}
        </p>
        <p v-else>{{ t('accounting.closing.stock_preflight.clear') }}</p>
        <ul v-if="acquisitionBlocked" class="space-y-1">
          <li v-for="(balance, account) in acquisitionPrecheck.pending" :key="account">
            {{ account }} · {{ formatMoney(balance) }}
          </li>
        </ul>
        <template v-if="acquisitionNeedsReview">
          <p>{{ t('accounting.closing.stock_preflight.actions') }}</p>
          <p v-if="acquisitionHasDebit">{{ t('accounting.closing.stock_preflight.transit_help') }}</p>
          <template v-if="acquisitionPrecheck.settlements_enabled">
            <p v-if="canSeeAcquisitionSources && auth.canWrite('accounting.journal.post')">{{ t('accounting.closing.stock_preflight.case_workflow') }}</p>
            <p v-else>{{ t('accounting.closing.stock_preflight.ask_accountant') }}</p>
          </template>
          <p v-else>
            {{ t(canEnableSettlements ? 'accounting.closing.stock_preflight.enable_option' : 'accounting.closing.stock_preflight.ask_admin',
              { option: t('stock.settings.accounting_method.option_settlements'), date: formatDate(state.period.starts_on) }) }}
          </p>
        </template>
        <StockClosingTasks v-if="methodA && auth.canRead('stock') && auth.canRead('accounting') && !auth.isClientRole"
          :period="state.period" :review="stockPayload" :precheck="acquisitionPrecheck" />
        <p v-else-if="methodA" class="text-muted">{{ t('accounting.closing.stock_preflight.restricted') }}</p>
        <p v-if="acquisitionPrecheck.tax_pending" class="text-warning-800" data-test="closing-stock-tax-pending">
          {{ t('accounting.closing.stock_preflight.tax_pending', { count: acquisitionPrecheck.tax_pending }) }}
        </p>
      </template>
      <p v-if="isClosing">{{ t(state.can_abort ? 'accounting.closing.stock_preflight.abort_available' : 'accounting.closing.stock_preflight.abort_blocked') }}</p>
      <div class="flex flex-wrap gap-2">
        <RouterLink v-if="auth.canRead('stock') && auth.canRead('accounting') && !acquisitionPrecheck.import_running" :to="stockReportLink" :class="btnOutline('neutral')">
          <TabIcon name="clipboardCheck" /> {{ t('stock.perpetual.check') }}
        </RouterLink>
        <RouterLink v-if="canSeeAcquisitionSources && acquisitionNeedsReview"
          :to="acquisitionLink('sources')" :class="btnOutline('neutral')">
          <TabIcon name="list" /> {{ t('stock.acquisition.sources') }}
        </RouterLink>
        <RouterLink v-if="canSeeAcquisitionSources && acquisitionNeedsReview && acquisitionPrecheck.settlements_enabled"
          :to="acquisitionLink('cases')" :class="btnOutline('neutral')">
          <TabIcon name="archive" /> {{ t('stock.acquisition.cases') }}
        </RouterLink>
        <RouterLink v-if="acquisitionNeedsReview && !acquisitionPrecheck.settlements_enabled && canEnableSettlements"
          :to="{ name: 'admin-settings', query: { tab: 'accounting' } }" :class="btnOutline('neutral')">
          <TabIcon name="clipboardCheck" /> {{ t('stock.settings.accounting_method.option_settlements') }}
        </RouterLink>
        <RouterLink v-if="!auth.isClientRole && auth.canRead('accounting') && auth.canRead('stock') && acquisitionPrecheck.tax_pending" :to="stockTaxLink" :class="btnOutline('neutral')">
          <TabIcon name="deduction" /> {{ t('stock.reports.tab_tax') }}
        </RouterLink>
        <button type="button" :class="btnOutline('neutral')" :disabled="busy || loading" @click="load">
          <TabIcon name="cycle" /> {{ t('stock.cutoff.refresh') }}
        </button>
      </div>
    </section>

    <p v-if="state?.expired_reopen_deadline" data-test="reopen-deadline-expired"
      class="mb-4 rounded-lg border border-warning-200 bg-warning-50 px-4 py-3 text-sm text-warning-800">
      {{ t('accounting.closing.reopen.expired', { date: formatDate(state.expired_reopen_deadline) }) }}
    </p>

    <!-- Rok převedený i s uzávěrkou původního systému: průvodce ji znovu neúčtuje a dimenze
         roku jsou kvůli převzaté uzávěrce zmrazené (jinak by se ptali, proč nejdou změnit). -->
    <div v-if="state?.closing_taken_over" data-test="closing-taken-over"
      class="mb-4 rounded-lg border border-primary-200 bg-primary-50 dark:bg-primary-500/[0.06] px-4 py-3 text-sm text-primary-800 dark:text-primary-200 space-y-1">
      <p class="font-medium">{{ t('accounting.closing.taken_over.title') }}</p>
      <p>{{ t('accounting.closing.taken_over.text') }}</p>
      <p>{{ t('accounting.closing.taken_over.dimensions') }}</p>
      <ClosingEntriesMisclassified v-if="state?.relabeled_closing_entry_ids?.length" revert hide-list :ok="false"
        :value="{ period_id: periodId, relabel_ids: state?.relabeled_closing_entry_ids ?? [] }" @changed="load(); loadLiveChecks()" />
    </div>

    <div v-if="loading && !state" class="text-center text-neutral-500 py-12 text-sm">{{ t('common.loading') }}</div>

    <div v-else-if="state" class="grid grid-cols-1 lg:grid-cols-[280px_1fr] gap-4">
      <!-- Levý sloupec: kroky -->
      <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-2 h-fit">
        <button v-for="key in stepOrder" :key="key" @click="selected = key"
          class="cursor-pointer w-full flex items-center gap-3 px-3 py-2.5 rounded-md text-left text-sm"
          :class="selected === key ? 'bg-primary-50 text-primary-700 font-medium' : 'hover:bg-neutral-50'">
          <span class="w-6 h-6 rounded-full flex items-center justify-center text-xs font-semibold shrink-0"
            :class="stepIconClass(key)">{{ stepIcon(key) }}</span>
          <span class="flex-1" :class="stepApplicable(key) ? '' : 'text-neutral-400'">
            {{ t(`accounting.closing.steps.${key}.title`) }}
          </span>
          <span v-if="!stepApplicable(key)" class="text-xs text-neutral-400">{{ t('accounting.closing.step_not_applicable') }}</span>
          <span v-else-if="step(key)?.status === 'skipped'" class="text-xs text-neutral-400">{{ t('accounting.closing.step_skipped') }}</span>
        </button>
      </div>

      <!-- Panel kroku -->
      <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-5 space-y-4 min-w-0">
        <div>
          <h2 class="text-lg font-semibold">{{ t(`accounting.closing.steps.${selected}.title`) }}</h2>
          <p v-if="selected !== 'stock' || !methodA" class="text-sm text-neutral-500 mt-0.5">{{ t(selected === 'deferred_tax' && state.accounting_framework !== 'cz_504'
            ? 'accounting.closing.steps.deferred_tax.description_500'
            : `accounting.closing.steps.${selected}.description`) }}</p>
        </div>

        <!-- 1) Precheck -->
        <template v-if="selected === 'precheck'">
          <div class="flex items-center gap-2">
            <button @click="runPrecheck" :disabled="busy || !['open', 'closing'].includes(state.period.status)"
              :class="btnFilled('primary')">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.play" /></svg>
              {{ t('accounting.closing.precheck_run') }}
            </button>
            <span v-if="precheckHasErrors" class="text-xs px-2 py-0.5 rounded bg-danger-50 text-danger-600 font-medium">
              {{ t('accounting.closing.precheck_errors') }}
            </span>
            <span v-else-if="precheckStale" class="text-xs px-2 py-0.5 rounded bg-warning-50 text-warning-700 font-medium">
              {{ t('accounting.closing.precheck_stale') }}
            </span>
          </div>
          <div v-if="precheckStale" class="rounded-lg border border-warning-200 bg-warning-50 dark:bg-warning-500/[0.06] px-3 py-2 text-sm text-warning-800 dark:text-warning-200">
            {{ t('accounting.closing.precheck_stale_hint') }}
          </div>
          <div v-if="precheckItems.length" class="overflow-x-auto" :class="{ 'opacity-50': precheckStale || liveChecksLoading }">
            <table class="w-full text-sm">
              <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
                <tr>
                  <!-- Šířky explicitně: popis kontroly je tu to podstatné, ale sám by
                       o místo prohrál s dlouhými hodnotami vpravo a smrskl se na
                       dvouslovné řádky. -->
                  <th class="px-3 py-2 text-left font-medium w-28">{{ t('accounting.closing.precheck_severity') }}</th>
                  <th class="px-3 py-2 text-left font-medium w-2/5">{{ t('accounting.closing.precheck_check') }}</th>
                  <th class="px-3 py-2 text-right font-medium">{{ t('accounting.closing.precheck_value') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-neutral-100">
                <tr v-for="c in precheckItems" :key="c.key">
                  <td class="px-3 py-1.5">
                    <span class="text-xs px-2 py-0.5 rounded font-medium" :class="c.ok ? 'bg-success-50 text-success-600' : severityClass(c.severity)">
                      {{ c.ok ? t('accounting.closing.severity.ok') : t(`accounting.closing.severity.${c.severity}`) }}
                    </span>
                  </td>
                  <td class="px-3 py-1.5">{{ checkLabel(c.key) }}</td>
                  <td class="px-3 py-1.5 text-right text-xs">
                    <!-- Pravidlo: SEZNAM jde vždy do popupu, inline zůstávají jen skalární
                         hodnoty. Dřív tu byly whitelisty podle klíče kontroly, které
                         vypisovaly 15–20 dokladů inline a zbytek schovaly do „+N" — u firmy
                         s tisícem nálezů je to pořád zeď textu a navíc se to chovalo jinak
                         než ostatní kontroly. CheckFindings rozhoduje podle TVARU dat, takže
                         nová kontrola se zachová správně, aniž by o ní kdokoli věděl. -->
                    <AccrualAgendaCheckValue v-if="c.key === 'deferrals_agenda_difference'" :value="c.value" />
                    <CheckFindings v-else-if="c.value !== null && typeof c.value === 'object'"
                      :check-key="c.key" :label="checkLabel(c.key)"
                      :value="c.value" :export-url="checkExportUrl(c.key)"
                      :list-link="docListLink(c.key)" :period-id="periodId" />
                    <span v-else class="font-mono break-all">{{ checkValue(c.value) }}</span>
                    <PriorPeriodStrayHint v-if="c.key === 'prior_period_open' && !c.ok" :value="c.value" />
                    <ClosingEntriesMisclassified v-if="c.key === 'closing_entries_misclassified' && !c.ok && c.value && typeof c.value === 'object'"
                      :value="c.value as Record<string, unknown>" :ok="c.ok" hide-list @changed="load(); loadLiveChecks()" />
                    <div v-if="c.key === 'entity_category_unavailable' && c.value && typeof c.value === 'object'
                        && 'mapping_period_id' in c.value && typeof c.value.mapping_period_id === 'number'"
                      class="mt-1 flex flex-wrap justify-end gap-x-3 gap-y-1">
                      <span v-if="'mapping_fiscal_year' in c.value" class="text-neutral-500">
                        {{ t('accounting.closing.turnover_mapping.period', { year: fiscalPeriodLabel(Number(c.value.mapping_fiscal_year)) }) }}
                      </span>
                      <RouterLink v-for="form in ['income_statement', 'income_statement_purpose']" :key="form"
                        :to="{ name: 'accounting-statement-mapping', query: { period_id: c.value.mapping_period_id, statement_type: form } }"
                        class="text-primary-700 underline">
                        {{ t(`accounting.closing.turnover_mapping.${form}`) }}
                      </RouterLink>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <EmptyState v-else dense accent="neutral" icon="clipboardCheck" :title="t('accounting.closing.precheck_empty')" />
        </template>

        <!-- 2) Odpisy -->
        <template v-else-if="selected === 'depreciation'">
          <!-- Bez odpisovaného majetku v období není co potvrzovat ani přeskakovat. -->
          <p v-if="!depreciationRequired" class="text-sm text-neutral-500">
            {{ t('accounting.closing.depreciation_not_applicable') }}
          </p>
          <p v-else class="text-sm text-neutral-600">
            {{ t('accounting.closing.depreciation_hint') }}
            <RouterLink to="/accounting/assets" class="text-primary-600 hover:text-primary-700 hover:underline">
              {{ t('accounting.closing.depreciation_link') }}
            </RouterLink>
          </p>
          <!-- Zaúčtování přímo z průvodce. Modul Majetek účtuje striktně do OTEVŘENÉHO
               období, takže po zahájení uzávěrky tam odpisy neprojdou (period_not_open) —
               tenhle endpoint je jediný, který smí zapsat do stavu „Uzavírá se". -->
          <div v-if="depreciationRequired && isClosing" class="mt-3">
            <button @click="bookDepreciation" :disabled="busy || bookingDepreciation" :class="btnOutline('primary')">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.play" /></svg>
              {{ t('accounting.closing.depreciation_book') }}
            </button>
            <p class="mt-1 text-xs text-neutral-500">{{ t('accounting.closing.depreciation_book_hint') }}</p>
          </div>
          <div v-if="depreciationRequired && step('depreciation')?.status === 'pending' && isClosing" class="space-y-3">
            <input v-model="stepNote.depreciation" type="text" :placeholder="t('accounting.closing.note_placeholder')"
              class="w-full max-w-md h-9 px-3 border border-neutral-300 rounded-md text-sm" />
            <div class="flex gap-2">
              <button @click="confirmStep('depreciation', 'done')" :disabled="busy" :class="btnFilled('success')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                {{ t('accounting.closing.step_confirm') }}
              </button>
              <button @click="confirmStep('depreciation', 'skipped')" :disabled="busy" :class="btnOutline('neutral')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
                {{ t('accounting.closing.step_skip') }}
              </button>
            </div>
          </div>
          <div v-else-if="depreciationRequired && step('depreciation')?.status !== 'pending'" class="text-sm text-success-600">
            {{ t('accounting.closing.step_done_at', { date: formatDate(step('depreciation')?.done_at) }) }}
          </div>
        </template>

        <!-- 3) Kurzové rozdíly -->
        <template v-else-if="selected === 'fx_revaluation'">
          <div v-if="state.closing_taken_over && isClosing && step('fx_revaluation')?.status === 'pending' && auth.canWrite('accounting.periods.close')"
            class="rounded-md border border-primary-200 bg-primary-50 dark:bg-primary-500/[0.06] px-3 py-2 text-sm text-primary-800 dark:text-primary-200 space-y-2" data-test="taken-over-skip-fx_revaluation">
            <p>{{ t('accounting.closing.taken_over.skip_hint') }}</p>
            <button @click="confirmStep('fx_revaluation', 'skipped')" :disabled="busy" :class="btnOutline('neutral')">{{ t('accounting.closing.taken_over.skip') }}</button>
          </div>
          <FxRevaluation504 v-if="state.accounting_framework === 'cz_504'" :supplier-id="state.period.supplier_id" :period-id="state.period.id"
            :row-version="rowVersion" :ends-on="state.period.ends_on" :can-write="isClosing && auth.canWrite('accounting.periods.close')"
            :can-revert="!!state.can_revert_fx_revaluation" @updated="load" />
          <div v-else-if="!isClosing && step('fx_revaluation')?.status === 'pending'" class="text-sm text-neutral-500">
            {{ t('accounting.closing.fx.needs_closing') }}
          </div>
          <template v-else>
            <FxSettlementDecisionList :decisions="fxDecisions" :period-id="periodId" :can-revoke="canDecideFx" @changed="loadFxPreview(true)" />
            <div v-if="fxLoading" class="text-sm text-neutral-500">{{ t('common.loading') }}</div>
            <FxUnprovenDocuments v-else-if="fxUnproven" :documents="fxUnproven" :period-id="periodId" :can-decide="canDecideFx" @changed="loadFxPreview(true)" />
            <div v-else-if="fxError && !fxPreview" data-testid="fx-error" class="rounded-lg border border-warning-200 bg-warning-50 dark:bg-warning-500/[0.06] px-3 py-2 text-sm text-warning-800 dark:text-warning-200">
              {{ fxError }}
            </div>
            <template v-else-if="fxPreview">
              <div v-if="fxPreview.rate_info?.length" class="flex flex-wrap gap-2 text-xs text-neutral-500">
                <span v-for="ri in fxPreview.rate_info" :key="ri.currency"
                  class="px-2 py-0.5 rounded bg-neutral-100">
                  {{ ri.currency }}: {{ ri.rate }} ({{ formatDate(ri.rate_date) }})<template v-if="ri.stale"> ⚠</template>
                </span>
              </div>
              <FxBalanceDayRateNotice :rate-info="fxPreview.rate_info ?? []" :as-of="state.period.ends_on" v-model:reason="fxStaleReason"
                :can-confirm="isClosing && auth.canWrite('accounting.periods.close')" :disabled="busy || fxLoading" @refreshed="loadFxPreview(true)" />

              <FxSettlementWarnings :warnings="fxPreview.warnings ?? []" />

              <!-- Saldokonto -->
              <FxSaldoDetails v-if="fxPreview.saldo?.detail?.length" :rows="fxPreview.saldo.detail" />
              <EmptyState v-else-if="!fxPreview.other_items?.lines?.length" dense accent="neutral" icon="swap" :title="t('accounting.closing.fx.no_open_items')" />

              <!-- Banka / valutová pokladna -->
              <div>
                <div class="flex items-center justify-between mb-2">
                  <h3 class="text-sm font-medium text-neutral-700">{{ t('accounting.closing.fx.bank_section') }}</h3>
                  <button @click="addBankRow"
                    class="cursor-pointer text-xs text-primary-600 hover:text-primary-700 font-medium">
                    + {{ t('accounting.closing.fx.add_cash_row') }}
                  </button>
                </div>
                <div v-for="row in fxPreview.bank?.review" :key="row.account_code"
                  class="mb-2 rounded-md border border-warning-200 bg-warning-50 px-3 py-2 text-sm text-warning-800">
                  <strong>{{ row.account_code }} ({{ row.currencies.join(', ') }})</strong>
                  <p v-if="row.currencies.length > 1">{{ t('accounting.closing.fx.bank_mixed') }}</p>
                  <p v-if="row.missing_lines">{{ t('accounting.closing.fx.bank_missing', { count: row.missing_lines }) }}</p>
                  <p v-if="row.unmarked_balance">{{ t('accounting.closing.fx.bank_unmarked', { amount: formatMoney(row.unmarked_balance, 'CZK') }) }}</p>
                </div>
                <datalist :id="`${pageId}-closing-fx-coa-options`">
                  <option v-for="a in pickableAccounts" :key="a.id" :value="a.account_code">{{ a.account_code }} - {{ a.name }}</option>
                </datalist>
                <div class="space-y-2">
                  <div v-for="(r, i) in bankRows" :key="i" class="grid grid-cols-12 gap-2 items-center">
                    <input v-model="r.account_code" :list="`${pageId}-closing-fx-coa-options`" type="text"
                      :placeholder="t('accounting.closing.fx.account')"
                      class="col-span-4 h-9 px-2 border border-neutral-300 rounded-md text-sm font-mono" />
                    <input v-model="r.currency_code" type="text" maxlength="3"
                      :placeholder="t('accounting.closing.fx.col_currency')"
                      class="col-span-3 h-9 px-2 border border-neutral-300 rounded-md text-sm font-mono uppercase" />
                    <input v-model.number="r.foreign_balance" type="number" step="0.01"
                      :placeholder="t('accounting.closing.fx.foreign_balance')"
                      class="col-span-4 h-9 px-2 border border-neutral-300 rounded-md text-sm text-right" />
                    <button @click="removeBankRow(i)"
                      class="col-span-1 cursor-pointer text-danger-500 hover:text-danger-600">✕</button>
                  </div>
                  <div v-if="!bankRows.length" class="text-xs text-neutral-400">{{ t('accounting.closing.fx.no_bank_rows') }}</div>
                </div>
              </div>

              <div v-for="section in fxLedgerSections" :key="section.title">
                <h3 class="text-sm font-medium text-neutral-700">{{ t(`accounting.closing.fx.${section.title}`) }}</h3>
                <p class="text-xs text-neutral-500 mb-2">{{ t('accounting.closing.fx.ledger_hint') }}</p>
                <div class="overflow-x-auto">
                  <table class="w-full text-sm">
                    <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
                      <tr>
                        <th class="px-3 py-2 text-left font-medium">{{ t('accounting.closing.fx.account') }}</th>
                        <th class="px-3 py-2 text-left font-medium w-20">{{ t('accounting.closing.fx.col_currency') }}</th>
                        <th class="px-3 py-2 text-right font-medium w-32">{{ t('accounting.closing.fx.foreign_balance') }}</th>
                        <th class="px-3 py-2 text-right font-medium w-28">{{ t('accounting.closing.fx.col_cnb_rate') }}</th>
                        <th class="px-3 py-2 text-right font-medium w-32">{{ t('accounting.closing.fx.col_ledger_czk') }}</th>
                        <th class="px-3 py-2 text-right font-medium w-32">{{ t('accounting.closing.fx.col_new_czk') }}</th>
                        <th class="px-3 py-2 text-right font-medium w-32">{{ t(section.title === 'other_items_section' ? 'accounting.closing.fx.col_increment' : 'accounting.closing.fx.col_diff') }}</th>
                      </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100">
                      <tr v-for="(l, i) in section.lines" :key="i">
                        <td class="px-3 py-1.5">
                          <span class="font-mono">{{ l.account_code }}</span>
                          <RouterLink v-if="'doc_id' in l" :to="`/other-items/${l.doc_id}`" class="ml-1 text-primary-700 hover:underline">{{ l.document_no || `#${l.doc_id}` }}</RouterLink>
                          <template v-else> {{ l.label }}</template>
                        </td>
                        <td class="px-3 py-1.5">{{ l.currency_code }}</td>
                        <td class="px-3 py-1.5 text-right font-mono">{{ formatMoney(l.foreign_balance, l.currency_code) }}</td>
                        <td class="px-3 py-1.5 text-right font-mono">{{ l.rate_cnb }}</td>
                        <td class="px-3 py-1.5 text-right font-mono">{{ formatMoney(l.ledger_czk) }}</td>
                        <td class="px-3 py-1.5 text-right font-mono">{{ formatMoney(l.new_czk) }}</td>
                        <td class="px-3 py-1.5 text-right font-mono" :class="{ 'text-success-600': l.direction === 'gain', 'text-danger-500': l.direction === 'loss' }">
                          {{ formatMoney(l.diff) }}
                        </td>
                      </tr>
                    </tbody>
                  </table>
                </div>
              </div>

              <!-- Součty + akce -->
              <div class="flex flex-wrap items-center justify-between gap-3 border-t border-neutral-200 pt-3">
                <div class="flex items-center gap-4 text-sm">
                  <span class="text-neutral-500">Σ 563:
                    <strong class="font-mono text-danger-500">{{ formatMoney(fxPreview.totals?.loss) }}</strong></span>
                  <span class="text-neutral-500">Σ 663:
                    <strong class="font-mono text-success-600">{{ formatMoney(fxPreview.totals?.gain) }}</strong></span>
                </div>
                <div class="flex flex-wrap gap-2">
                  <button @click="loadFxPreview(true)" :disabled="fxLoading" :class="btnOutline('neutral')">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
                    {{ t('accounting.closing.fx.recalc') }}
                  </button>
                  <button v-if="isClosing" @click="bookFx" :disabled="busy || fxBookBlocked" :class="btnFilled('success')">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                    {{ t('accounting.closing.fx.book') }}
                  </button>
                  <button v-if="state.can_revert_fx_revaluation && auth.canWrite('accounting.periods.close')" @click="revertFx" :disabled="busy" :class="btnOutline('danger')">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
                    {{ t('accounting.closing.fx.revert') }}
                  </button>
                </div>
              </div>
            </template>
          </template>
        </template>

        <!-- 4/5) Dohady + časové rozlišení -->
        <template v-else-if="selected === 'estimates' || selected === 'deferrals'">
          <!-- Položky agendy Časové rozlišení: roční rozpuštění zaúčtuje krok, měsíční řádky patří do agendy. -->
          <AccrualClosingBlock v-if="selected === 'deferrals'" :period-id="periodId" :period-status="state?.period.status ?? null"
            :row-version="rowVersion" class="mb-3 max-w-3xl" @posted="load" />
          <div v-if="!isClosing && step(selected)?.status === 'pending'" class="text-sm text-neutral-500">
            {{ t('accounting.closing.assist.needs_closing') }}
          </div>
          <template v-else>
            <!-- Auto-návrh dohadů (K10) — jen krok estimates, opakující se náklad bez faktury -->
            <div v-if="selected === 'estimates' && isClosing" class="border border-neutral-200 rounded-md p-3 space-y-3 max-w-3xl">
              <div class="flex flex-wrap items-center gap-2">
                <button @click="loadEstimatesSuggest" :disabled="busy || estimatesSuggestLoading" :class="btnOutline('neutral')">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
                  {{ t('accounting.closing.estimates.suggest') }}
                </button>
                <span v-if="estimatesSuggest" class="text-xs text-neutral-500">
                  {{ t('accounting.closing.provisions.as_of') }}: {{ formatDate(estimatesSuggest.as_of) }}
                </span>
              </div>
              <p class="text-xs text-neutral-500">{{ t('accounting.closing.estimates.suggest_hint') }}</p>

              <div v-if="estimatesSuggest && estimatesSuggest.items.length" class="overflow-x-auto">
                <table class="w-full text-sm">
                  <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
                    <tr>
                      <th class="px-2 py-2 text-left font-medium">{{ t('accounting.closing.estimates.col_vendor') }}</th>
                      <th class="px-2 py-2 text-right font-medium">{{ t('accounting.closing.estimates.col_last_invoice') }}</th>
                      <th class="px-2 py-2 text-right font-medium">{{ t('accounting.closing.estimates.col_months') }}</th>
                      <th class="px-2 py-2 text-center font-medium">{{ t('accounting.closing.assist.counter_account') }}</th>
                      <th class="px-2 py-2 text-right font-medium">{{ t('accounting.closing.estimates.col_suggested') }}</th>
                      <th class="px-2 py-2"></th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-neutral-100">
                    <tr v-for="it in estimatesSuggest.items" :key="it.vendor_id">
                      <td class="px-2 py-1.5">{{ it.vendor_name }}</td>
                      <td class="px-2 py-1.5 text-right whitespace-nowrap">{{ formatDate(it.last_invoice_date) }}</td>
                      <td class="px-2 py-1.5 text-right">{{ it.months_present }}</td>
                      <td class="px-2 py-1.5 text-center font-mono">{{ it.counter_account || '—' }}</td>
                      <td class="px-2 py-1.5 text-right font-mono">{{ formatMoney(it.suggested_amount) }}</td>
                      <td class="px-2 py-1.5 text-right">
                        <button @click="applyEstimateSuggestion(it)" :disabled="busy" class="cursor-pointer text-xs text-primary-600 hover:text-primary-700 font-medium">
                          {{ t('accounting.closing.estimates.apply') }}
                        </button>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
              <EmptyState v-else-if="estimatesSuggest" dense accent="neutral" icon="cycle" :title="t('accounting.closing.estimates.none')" />
            </div>

            <!-- Asistent -->
            <div v-if="isClosing" class="grid grid-cols-1 sm:grid-cols-2 gap-3 max-w-2xl">
              <div class="sm:col-span-2">
                <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.closing.assist.rule') }}</label>
                <select v-model="assistForm.rule_key" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm bg-surface">
                  <option value="">—</option>
                  <option v-for="rk in ASSIST_RULES[selected]" :key="rk" :value="rk">{{ ruleLabel(rk) }}</option>
                </select>
              </div>
              <div>
                <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.closing.assist.amount') }}</label>
                <input v-model.number="assistForm.amount" type="number" step="0.01" min="0"
                  class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm text-right" />
              </div>
              <div>
                <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.closing.assist.counter_account') }}</label>
                <input v-model="assistForm.counter_account" :list="`${pageId}-closing-assist-coa-options`" type="text"
                  class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono" />
                <datalist :id="`${pageId}-closing-assist-coa-options`">
                  <option v-for="a in pickableAccounts" :key="a.id" :value="a.account_code">{{ a.account_code }} - {{ a.name }}</option>
                </datalist>
              </div>
              <div class="sm:col-span-2">
                <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.closing.assist.description') }}</label>
                <input v-model="assistForm.description" type="text"
                  class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
              </div>
              <div class="sm:col-span-2">
                <button @click="createAssisted(selected)" :disabled="busy" :class="btnFilled('primary')">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
                  {{ t('accounting.closing.assist.create') }}
                </button>
              </div>
            </div>

            <!-- §DM / Task 11: časové rozlišení drobného majetku (381) — volitelná politika -->
            <div v-if="selected === 'deferrals'" class="border border-neutral-200 rounded-md p-3 space-y-3">
              <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-sm font-medium text-neutral-700 mr-auto">{{ t('accounting.closing.small_asset.title') }}</h3>
                <select v-model="saAccrualForm.mode" class="h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface">
                  <option value="none">{{ t('accounting.closing.small_asset.mode_none') }}</option>
                  <option value="pro_rata">{{ t('accounting.closing.small_asset.mode_pro_rata') }}</option>
                  <option value="flat_pct">{{ t('accounting.closing.small_asset.mode_flat_pct') }}</option>
                </select>
                <input v-if="saAccrualForm.mode === 'flat_pct'" v-model.number="saAccrualForm.pct" type="number" step="0.01" min="0" max="100"
                  :title="t('accounting.closing.small_asset.pct_label')"
                  class="h-9 w-20 px-2 border border-neutral-300 rounded-md text-sm text-right" />
                <input v-if="saAccrualForm.mode === 'flat_pct'" v-model.number="saAccrualForm.materiality_limit" type="number" step="0.01" min="0"
                  :placeholder="t('accounting.closing.small_asset.materiality_ph')" :title="t('accounting.closing.small_asset.materiality_label')"
                  class="h-9 w-36 px-2 border border-neutral-300 rounded-md text-sm text-right" />
                <button @click="loadSmallAssetAccrual()" :disabled="busy || saAccrualLoading" :class="btnOutline('neutral')">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
                  {{ t('accounting.closing.small_asset.reload') }}
                </button>
              </div>
              <p class="text-xs text-neutral-500">{{ t('accounting.closing.small_asset.hint') }}</p>
              <p v-if="saAccrualForm.mode === 'flat_pct'" class="text-xs text-neutral-500">{{ t('accounting.closing.small_asset.materiality_hint') }}</p>
              <p v-if="saAccrualForm.mode === 'flat_pct' && saAccrualPreview?.materiality && !saAccrualPreview.materiality.passes"
                class="text-xs text-warning-700 bg-warning-50 dark:bg-warning-500/[0.06] border border-warning-200 rounded px-2 py-1">
                {{ saAccrualPreview.materiality.limit == null
                  ? t('accounting.closing.small_asset.materiality_missing')
                  : t('accounting.closing.small_asset.materiality_over', { base: formatMoney(saAccrualPreview.materiality.base), limit: formatMoney(saAccrualPreview.materiality.limit) }) }}
              </p>
              <template v-if="saAccrualPreview">
                <div class="overflow-x-auto" v-if="saAccrualPreview.items.length">
                  <table class="w-full text-sm">
                    <thead>
                      <tr class="text-left text-neutral-500 border-b border-neutral-200">
                        <th class="py-1 pr-2">{{ t('accounting.closing.small_asset.col_name') }}</th>
                        <th class="py-1 px-2">{{ t('accounting.closing.small_asset.col_acquired') }}</th>
                        <th class="py-1 px-2 text-right">{{ t('accounting.closing.small_asset.col_price') }}</th>
                        <th class="py-1 pl-2 text-right">{{ t('accounting.closing.small_asset.col_deferred') }}</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="it in saAccrualPreview.items" :key="it.small_asset_id" class="border-b border-neutral-100">
                        <td class="py-1 pr-2">{{ it.name }}</td>
                        <td class="py-1 px-2">{{ formatDate(it.acquisition_date) }}</td>
                        <td class="py-1 px-2 text-right font-mono">{{ formatMoney(it.price) }}</td>
                        <td class="py-1 pl-2 text-right font-mono">{{ it.deferred_amount == null ? '—' : formatMoney(it.deferred_amount) }}</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
                <EmptyState v-else dense accent="neutral" icon="box" :title="t('accounting.closing.small_asset.no_cards')" />
                <div class="text-sm space-y-1">
                  <div class="flex justify-between"><span>{{ t('accounting.closing.small_asset.total_deferred') }}</span><span class="font-mono font-medium">{{ formatMoney(saAccrualPreview.total) }}</span></div>
                  <div class="flex justify-between text-neutral-500"><span>{{ t('accounting.closing.small_asset.cards_total') }}</span><span class="font-mono">{{ formatMoney(saAccrualPreview.cards_total) }}</span></div>
                  <div class="flex justify-between text-neutral-500"><span>{{ t('accounting.closing.small_asset.breakdown_501') }}</span><span class="font-mono">{{ formatMoney(saAccrualPreview.breakdown_501_small_asset) }}</span></div>
                  <div v-if="Math.abs(saAccrualPreview.cards_vs_501_diff) >= 0.01" class="flex justify-between text-amber-600">
                    <span>{{ t('accounting.closing.small_asset.diff') }}</span><span class="font-mono">{{ formatMoney(saAccrualPreview.cards_vs_501_diff) }}</span>
                  </div>
                </div>
                <div v-if="saAccrualPreview.existing" class="text-xs text-success-600">
                  {{ t('accounting.closing.small_asset.existing', { amount: formatMoney(saAccrualPreview.existing.amount ?? 0) }) }}
                </div>
                <div v-if="saAccrualPreview.post_blocked" data-test="small-asset-post-blocked"
                  class="rounded-md border border-primary-200 bg-primary-50 dark:bg-primary-500/[0.06] px-3 py-2 text-sm text-primary-800 dark:text-primary-200">
                  {{ saAccrualPreview.post_blocked === 'closing_taken_over'
                    ? t('accounting.closing.small_asset.taken_over')
                    : t('accounting.closing.small_asset.booked_outside', {
                      amount: formatMoney(saAccrualPreview.booked_outside?.amount ?? 0),
                      entries: (saAccrualPreview.booked_outside?.entries ?? []).map(e => e.document_no ?? `#${e.entry_id}`).join(', '),
                    }) }}
                </div>
                <button v-if="isClosing && !saAccrualPreview.post_blocked" @click="runSmallAssetAccrual" :disabled="busy" :class="btnFilled('primary')" data-test="small-asset-post">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                  {{ t('accounting.closing.small_asset.post') }}
                </button>
              </template>
            </div>

            <!-- §DČR / Task 12: časové rozlišení nákladů příštích období (381) z označených faktur -->
            <div v-if="selected === 'deferrals'" class="border border-neutral-200 rounded-md p-3 space-y-3">
              <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-sm font-medium text-neutral-700 mr-auto">{{ t('accounting.closing.prepaid_expense.title') }}</h3>
                <button @click="loadPrepaidExpenseAccrual" :disabled="busy || peAccrualLoading" :class="btnOutline('neutral')">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
                  {{ t('accounting.closing.prepaid_expense.reload') }}
                </button>
              </div>
              <p class="text-xs text-neutral-500">{{ t('accounting.closing.prepaid_expense.hint') }}</p>
              <template v-if="peAccrualPreview">
                <div class="overflow-x-auto" v-if="peAccrualPreview.items.length">
                  <table class="w-full text-sm">
                    <thead>
                      <tr class="text-left text-neutral-500 border-b border-neutral-200">
                        <th class="py-1 pr-2">{{ t('accounting.closing.prepaid_expense.col_document') }}</th>
                        <th class="py-1 px-2">{{ t('accounting.closing.prepaid_expense.col_period') }}</th>
                        <th class="py-1 px-2 text-right">{{ t('accounting.closing.prepaid_expense.col_account') }}</th>
                        <th class="py-1 pl-2 text-right">{{ t('accounting.closing.prepaid_expense.col_deferred') }}</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="(it, i) in peAccrualPreview.items" :key="`${it.source}:${it.item_id}:${it.credit_account}:${i}`" class="border-b border-neutral-100">
                        <td class="py-1 pr-2">
                          <RouterLink v-if="it.other_item_id !== null" :to="`/other-items/${it.other_item_id}`" class="text-primary-700 hover:underline">{{ it.vendor_invoice_number }}</RouterLink>
                          <span v-else>{{ it.vendor_invoice_number }}</span>
                          <span class="block text-xs text-neutral-400">{{ it.description }}</span>
                        </td>
                        <td class="py-1 px-2 whitespace-nowrap">{{ formatDate(it.accrual_from) }} – {{ formatDate(it.accrual_to) }}</td>
                        <td class="py-1 px-2 text-right font-mono">{{ it.credit_account }}</td>
                        <td class="py-1 pl-2 text-right font-mono">{{ formatMoney(it.deferred_amount) }}</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
                <EmptyState v-else dense accent="neutral" icon="doc" :title="t('accounting.closing.prepaid_expense.no_items')" />
                <div class="text-sm space-y-1">
                  <div class="flex justify-between"><span>{{ t('accounting.closing.prepaid_expense.total_deferred') }}</span><span class="font-mono font-medium">{{ formatMoney(peAccrualPreview.total) }}</span></div>
                </div>
                <div v-if="peAccrualPreview.existing" class="text-xs text-success-600">
                  {{ t('accounting.closing.prepaid_expense.existing', { amount: formatMoney(peAccrualPreview.existing.amount ?? 0) }) }}
                </div>
                <button v-if="isClosing" @click="runPrepaidExpenseAccrual" :disabled="busy" :class="btnFilled('primary')">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                  {{ t('accounting.closing.prepaid_expense.post') }}
                </button>
              </template>
            </div>

            <!-- Časové rozlišení výnosů příštích období (384) z označených vydaných faktur -->
            <div v-if="selected === 'deferrals'" class="border border-neutral-200 rounded-md p-3 space-y-3" data-test="deferred-revenue-block">
              <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-sm font-medium text-neutral-700 mr-auto">{{ t('accounting.closing.deferred_revenue.title') }}</h3>
                <button @click="loadDeferredRevenueAccrual" :disabled="busy || drAccrualLoading" :class="btnOutline('neutral')">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
                  {{ t('accounting.closing.deferred_revenue.reload') }}
                </button>
              </div>
              <p class="text-xs text-neutral-500">{{ t('accounting.closing.deferred_revenue.hint') }}</p>
              <template v-if="drAccrualPreview">
                <div class="overflow-x-auto" v-if="drAccrualPreview.items.length">
                  <table class="w-full text-sm">
                    <thead>
                      <tr class="text-left text-neutral-500 border-b border-neutral-200">
                        <th class="py-1 pr-2">{{ t('accounting.closing.deferred_revenue.col_document') }}</th>
                        <th class="py-1 px-2">{{ t('accounting.closing.deferred_revenue.col_period') }}</th>
                        <th class="py-1 px-2 text-right">{{ t('accounting.closing.deferred_revenue.col_account') }}</th>
                        <th class="py-1 pl-2 text-right">{{ t('accounting.closing.deferred_revenue.col_deferred') }}</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="(it, i) in drAccrualPreview.items" :key="`${it.source}:${it.item_id}:${it.debit_account}:${i}`" class="border-b border-neutral-100">
                        <td class="py-1 pr-2">
                          <RouterLink v-if="it.invoice_id !== null" :to="`/invoices/${it.invoice_id}`" class="text-primary-700 hover:underline">{{ it.invoice_number }}</RouterLink>
                          <RouterLink v-else-if="it.other_item_id !== null" :to="`/other-items/${it.other_item_id}`" class="text-primary-700 hover:underline">{{ it.invoice_number }}</RouterLink>
                          <span v-else>{{ it.invoice_number }}</span>
                          <span class="block text-xs text-neutral-400">{{ it.description }}</span>
                        </td>
                        <td class="py-1 px-2 whitespace-nowrap">{{ formatDate(it.accrual_from) }} – {{ formatDate(it.accrual_to) }}</td>
                        <td class="py-1 px-2 text-right font-mono">{{ it.debit_account }}</td>
                        <td class="py-1 pl-2 text-right font-mono">{{ formatMoney(it.deferred_amount) }}</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
                <EmptyState v-else dense accent="neutral" icon="doc" :title="t('accounting.closing.deferred_revenue.no_items')" />
                <div class="text-sm space-y-1">
                  <div class="flex justify-between"><span>{{ t('accounting.closing.deferred_revenue.total_deferred') }}</span><span class="font-mono font-medium">{{ formatMoney(drAccrualPreview.total) }}</span></div>
                </div>
                <div v-if="drAccrualPreview.existing" class="text-xs text-success-600">
                  {{ t('accounting.closing.deferred_revenue.existing', { amount: formatMoney(drAccrualPreview.existing.amount ?? 0) }) }}
                </div>
                <button v-if="isClosing" @click="runDeferredRevenueAccrual" :disabled="busy" :class="btnFilled('primary')">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                  {{ t('accounting.closing.deferred_revenue.post') }}
                </button>
              </template>
            </div>

            <!-- Vytvořené zápisy -->
            <div v-if="assistedEntries(selected).length">
              <h3 class="text-sm font-medium text-neutral-700 mb-2">{{ t('accounting.closing.assist.created_entries') }}</h3>
              <div class="divide-y divide-neutral-100 border border-neutral-200 rounded-md">
                <div v-for="e in assistedEntries(selected)" :key="e.id"
                  class="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                  <div>
                    <span class="font-mono">{{ e.document_no || `#${e.id}` }}</span>
                    <span v-if="e.description" class="text-neutral-500 ml-2">{{ e.description }}</span>
                  </div>
                  <div class="flex items-center gap-3">
                    <span v-if="e.amount !== undefined" class="font-mono">{{ formatMoney(e.amount) }}</span>
                    <button v-if="isClosing" @click="reverseAssisted(e.id)" :disabled="busy"
                      class="cursor-pointer text-xs text-danger-500 hover:text-danger-600 font-medium">
                      {{ t('accounting.closing.assist.reverse') }}
                    </button>
                  </div>
                </div>
              </div>
            </div>

            <!-- Confirm / skip -->
            <div v-if="step(selected)?.status === 'pending' && isClosing" class="flex gap-2 border-t border-neutral-200 pt-3">
              <button @click="confirmStep(selected, 'done')" :disabled="busy" :class="btnFilled('success')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                {{ t('accounting.closing.step_confirm') }}
              </button>
              <button @click="confirmStep(selected, 'skipped')" :disabled="busy" :class="btnOutline('neutral')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
                {{ t('accounting.closing.step_skip') }}
              </button>
            </div>
            <div v-else-if="step(selected)?.status !== 'pending'" class="text-sm text-success-600">
              {{ t('accounting.closing.step_done_at', { date: formatDate(step(selected)?.done_at) }) }}
            </div>
          </template>
        </template>

        <!-- D9) Opravné položky k pohledávkám -->
        <template v-else-if="selected === 'provisions'">
          <AssetReserve504 v-if="state?.accounting_framework === 'cz_504' && auth.can('assets')" :period-id="periodId" :row-version="rowVersion" :can-write="auth.canWrite('accounting.periods.close')" :is-closing="isClosing" @updated="load" />
          <LegalProvisions504 v-if="state?.accounting_framework === 'cz_504'" :period-id="periodId" :row-version="rowVersion" :can-write="auth.canWrite('accounting.periods.close')" :is-closing="isClosing" @updated="load" />
          <div v-if="state?.accounting_framework === 'cz_504' && isClosing && auth.canWrite('accounting.periods.close')" class="flex flex-wrap gap-2 border-t border-neutral-200 pt-3">
            <template v-if="step('provisions')?.status === 'pending'">
              <button @click="confirmStep('provisions', 'done')" :disabled="busy" :class="btnFilled('success')" data-test="provisions504-confirm">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                {{ t('accounting.closing.step_confirm') }}
              </button>
              <button v-if="!assistedEntries('provisions').length" @click="confirmStep('provisions', 'skipped')" :disabled="busy" :class="btnOutline('neutral')" data-test="provisions504-skip">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
                {{ t('accounting.closing.step_skip') }}
              </button>
            </template>
            <button v-else-if="!assistedEntries('provisions').length" @click="revertStep('provisions')" :disabled="busy" :class="btnOutline('danger')" data-test="provisions504-revert">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
              {{ t('accounting.closing.revert.button') }}
            </button>
          </div>
          <div v-if="state?.accounting_framework !== 'cz_504' && !isClosing && step('provisions')?.status === 'pending'" class="text-sm text-neutral-500">
            {{ t('accounting.closing.assist.needs_closing') }}
          </div>
          <template v-else-if="state?.accounting_framework !== 'cz_504'">
            <div class="flex flex-wrap items-center gap-2">
              <button @click="loadProvisions()" :disabled="busy || provisionsLoading" :class="btnOutline('neutral')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
                {{ t('accounting.closing.provisions.reload') }}
              </button>
              <span v-if="provisionsPreview" class="text-xs text-neutral-500">
                {{ t('accounting.closing.provisions.as_of') }}: {{ formatDate(provisionsPreview.as_of) }}
              </span>
            </div>
            <p class="text-xs text-neutral-500">{{ t('accounting.closing.provisions.rule_hint') }}</p>

            <div v-if="provisionsPreview && provisionsPreview.items.length" class="overflow-x-auto">
              <table class="w-full text-sm">
                <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
                  <tr>
                    <th class="px-2 py-2 text-left font-medium">{{ t('accounting.closing.provisions.col_document') }}</th>
                    <th class="px-2 py-2 text-left font-medium">{{ t('accounting.closing.provisions.col_partner') }}</th>
                    <th class="px-2 py-2 text-right font-medium">{{ t('accounting.closing.provisions.col_due') }}</th>
                    <th class="px-2 py-2 text-right font-medium">{{ t('accounting.closing.provisions.col_months') }}</th>
                    <th class="px-2 py-2 text-right font-medium">{{ t('accounting.closing.provisions.col_remaining') }}</th>
                    <th class="px-2 py-2 text-center font-medium">{{ t('accounting.closing.provisions.col_suggestion') }}</th>
                    <th class="px-2 py-2 text-right font-medium w-32">{{ t('accounting.closing.provisions.col_legal') }}</th>
                    <th class="px-2 py-2 text-left font-medium w-28">{{ t('accounting.closing.provisions.col_section') }}</th>
                    <th class="px-2 py-2 text-right font-medium w-32">{{ t('accounting.closing.provisions.col_acct') }}</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100">
                  <tr v-for="(it, index) in provisionsPreview.items" :key="`${provisionsLoads}:${it.invoice_id}`">
                    <td class="px-2 py-1.5 font-mono">{{ it.document_no || `#${it.invoice_id}` }}</td>
                    <td class="px-2 py-1.5">{{ it.partner_name }}</td>
                    <td class="px-2 py-1.5 text-right whitespace-nowrap">{{ formatDate(it.due_date) }}</td>
                    <td class="px-2 py-1.5 text-right">{{ it.months_overdue }}</td>
                    <td class="px-2 py-1.5 text-right font-mono">{{ formatMoney(it.remaining) }}</td>
                    <td class="px-2 py-1.5 text-center text-xs">
                      <span v-if="it.legal_section" class="px-2 py-0.5 rounded bg-primary-50 text-primary-700 font-medium">
                        §{{ it.legal_section }} · {{ Math.round(it.suggested_legal_pct * 100) }}&nbsp;%
                      </span>
                      <span v-else class="text-neutral-400">—</span>
                      <div v-if="it.potentially_time_barred" class="mt-1 text-warning-700 normal-case whitespace-normal">
                        {{ t('accounting.closing.provisions.time_barred_warning') }}
                      </div>
                    </td>
                    <td class="px-2 py-1.5">
                      <TaxAmountInput v-if="provisionInputs[it.invoice_id]" v-model="provisionInputs[it.invoice_id].legal"
                        small step="0.01" min="0" :disabled="!isClosing" v-bind="provisionAmount(index, 'legal_amount')"
                        class="mt-0! w-28! text-right font-mono" :data-testid="`provision-legal-${it.invoice_id}`" />
                    </td>
                    <!-- Paragraf ZoR — bez něj se zákonná OP nedostane do rozpadu tabulky C
                         přílohy č. 1 II. oddílu DPPO (VetaG, ř. 3–11). -->
                    <td class="px-2 py-1.5">
                      <select v-if="provisionInputs[it.invoice_id]" v-model="provisionInputs[it.invoice_id].section"
                        :disabled="!isClosing || !Number(provisionInputs[it.invoice_id].legal)"
                        class="w-24 h-8 px-1 border border-neutral-300 rounded-md text-sm bg-surface">
                        <option :value="null">{{ t('accounting.closing.provisions.section_none') }}</option>
                        <option v-for="s in LEGAL_SECTIONS" :key="s" :value="s">§&nbsp;{{ s }}</option>
                      </select>
                      <span v-if="provisionRejected(`items.${index}.legal_section`)" class="block text-xs text-danger-500 mt-0.5">{{ provisionRejected(`items.${index}.legal_section`) }}</span>
                    </td>
                    <td class="px-2 py-1.5">
                      <TaxAmountInput v-if="provisionInputs[it.invoice_id]" v-model="provisionInputs[it.invoice_id].acct"
                        small step="0.01" min="0" :disabled="!isClosing" v-bind="provisionAmount(index, 'acct_amount')"
                        class="mt-0! w-28! text-right font-mono" :data-testid="`provision-acct-${it.invoice_id}`" />
                    </td>
                  </tr>
                </tbody>
                <tfoot v-if="provisionsPreview.page_totals" class="text-xs text-neutral-600 border-t-2 border-neutral-200">
                  <tr>
                    <td class="px-2 py-2 font-medium" colspan="4">{{ t('accounting.closing.provisions.page_total') }}</td>
                    <td class="px-2 py-2 text-right font-mono">{{ formatMoney(provisionsPreview.page_totals.remaining) }}</td>
                    <td></td>
                    <td class="px-2 py-2 text-right font-mono">{{ formatMoney(provisionsPreview.page_totals.suggested_legal) }}</td>
                    <td></td>
                    <td></td>
                  </tr>
                </tfoot>
              </table>
            </div>
            <EmptyState v-else-if="provisionsPreview" dense accent="neutral" icon="coin" :title="t('accounting.closing.provisions.none')" />
            <p v-if="provisionsDirty" class="text-sm text-warning-700">{{ t('accounting.closing.provisions.save_before_page') }}</p>
            <fieldset v-if="provisionsPreview" :disabled="busy || provisionsLoading || provisionsDirty">
              <PaginationBar :page="provisionsPage" :per-page="provisionsPreview.pagination.per_page" :total="provisionsPreview.pagination.total" embedded @update:page="loadProvisions" />
            </fieldset>

            <div class="flex flex-wrap gap-2 border-t border-neutral-200 pt-3">
              <button v-if="isClosing" @click="runProvisions" :disabled="busy || provisionsLoading || !provisionsPreview" :class="btnFilled('primary')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                {{ t('accounting.closing.provisions.book_page') }}
              </button>
              <button v-if="isClosing && step('provisions')?.status === 'pending'" @click="confirmStep('provisions', 'skipped')" :disabled="busy" :class="btnOutline('neutral')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
                {{ t('accounting.closing.step_skip') }}
              </button>
              <button v-if="isClosing && step('provisions')?.status !== 'pending' && auth.canWrite('accounting.periods.close')" @click="revertStep('provisions')" :disabled="busy" :class="btnOutline('danger')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
                {{ t('accounting.closing.revert.button') }}
              </button>
            </div>
            <div v-if="step('provisions')?.status === 'done'" class="text-sm text-success-600">
              {{ t('accounting.closing.step_done_at', { date: formatDate(step('provisions')?.done_at) }) }}
            </div>
          </template>
        </template>

        <template v-else-if="selected === 'deferred_tax' && state?.accounting_framework === 'cz_504'">
          <DeferredTax504Panel :period-id="periodId" :row-version="rowVersion" :can-write="isClosing && auth.canWrite('accounting.periods.close') && !busy" @updated="load" />
        </template>

        <!-- Odložená daň u ostatních firem (500): volitelný krok, uzavření knih neblokuje. -->
        <template v-else-if="selected === 'deferred_tax'">
          <div v-if="!isClosing && step('deferred_tax')?.status === 'pending'" class="text-sm text-neutral-500">
            {{ t('accounting.closing.assist.needs_closing') }}
          </div>
          <DeferredTax500Panel v-else :period-id="periodId" :row-version="rowVersion" :step="step('deferred_tax')"
            :is-closing="isClosing" :can-write="auth.canWrite('accounting.periods.close')" :busy="busy"
            @book="bookDeferredTax" @skip="confirmStep('deferred_tax', 'skipped')" @revert="revertStep('deferred_tax')" />
        </template>

        <!-- Převod podílu na výsledku hospodaření společníkům (v.o.s., k.s.) -->
        <template v-else-if="selected === 'partner_share'">
          <div v-if="!isClosing && step('partner_share')?.status === 'pending'" class="text-sm text-neutral-500">
            {{ t('accounting.closing.assist.needs_closing') }}
          </div>
          <PartnerSharePanel v-else :period-id="periodId" :row-version="rowVersion" :step="step('partner_share')"
            :is-closing="isClosing" :can-write="auth.canWrite('accounting.periods.close')" :busy="busy"
            @book="bookPartnerShare" @revert="revertStep('partner_share')" @select="k => selected = k" />
        </template>

        <!-- D11) Splatná daň z příjmů -->
        <template v-else-if="selected === 'income_tax'">
          <div v-if="!isClosing && step('income_tax')?.status === 'pending'" class="text-sm text-neutral-500">
            {{ t('accounting.closing.assist.needs_closing') }}
          </div>
          <template v-else>
            <div v-if="incomeTaxStale" data-test="income-tax-stale"
              class="rounded-md border border-warning-500/30 bg-warning-50 px-3 py-2 text-sm text-warning-800 space-y-2">
              <p>{{ t('accounting.closing.income_tax.stale', { steps: incomeTaxStaleSteps }) }}</p>
              <button v-if="isClosing && auth.canWrite('accounting.periods.close')"
                @click="confirmStep('income_tax', step('income_tax')?.status === 'skipped' ? 'skipped' : 'done')"
                :disabled="busy" :class="btnOutline('neutral')" data-test="income-tax-stale-confirm">
                {{ t('accounting.closing.income_tax.stale_confirm') }}
              </button>
            </div>
            <div v-if="incomeTaxPreview" class="text-sm space-y-1">
              <div v-if="!incomeTaxPreview.applicable" class="rounded-md bg-warning-50 px-3 py-2 text-warning-800">
                {{ t(incomeTaxPreview.not_applicable_reason === 'partnership_vos' ? 'accounting.closing.income_tax.not_applicable_vos' : 'accounting.closing.income_tax.not_applicable_fo') }}
              </div>
              <template v-else>
              <div v-if="incomeTaxPreview.suggested_source === 'finalized_return'">
                {{ t('accounting.closing.income_tax.suggested') }}:
                <strong class="font-mono">{{ formatMoney(incomeTaxPreview.suggested_amount || 0) }}</strong>
                <p v-if="incomeTaxPreview.return_books?.reason === 'vh_differs_tax_same'" class="text-xs text-neutral-500" data-test="income-tax-return-vh-differs">
                  {{ t('accounting.closing.income_tax.return_vh_differs', { difference: formatMoney(incomeTaxPreview.return_books.vh_difference ?? 0) }) }}
                </p>
              </div>
              <div v-else-if="incomeTaxPreview.suggested_source === 'computed_from_ledger'" class="text-warning-700">
                {{ t('accounting.closing.income_tax.computed_from_ledger') }}:
                <strong class="font-mono">{{ formatMoney(incomeTaxPreview.suggested_amount || 0) }}</strong>
              </div>
              <div v-else-if="incomeTaxPreview.suggested_source === 'computed_from_assessment'" class="text-warning-700" data-test="income-tax-from-assessment">
                {{ t('accounting.closing.income_tax.computed_from_assessment') }}:
                <strong class="font-mono">{{ formatMoney(incomeTaxPreview.suggested_amount || 0) }}</strong>
              </div>
              <div v-else-if="incomeTaxPreview.suggested_unavailable" class="rounded-md bg-warning-50 px-3 py-2 text-warning-800 space-y-2" data-test="income-tax-unavailable">
                <p>{{ t('accounting.closing.income_tax.suggestion_unavailable', { reason: incomeTaxPreview.suggested_unavailable.message }) }}</p>
                <template v-if="incomeTaxPreview.suggested_unavailable.origin === 'return_inputs'">
                  <p class="text-sm" data-test="income-tax-unavailable-return-hint">{{ t('accounting.closing.income_tax.return_inputs_hint') }}</p>
                  <RouterLink v-if="auth.can('reports')" data-test="income-tax-unavailable-return" class="whitespace-nowrap" :class="btnOutline('primary')" :to="incomeTaxReturnRoute(incomeTaxPreview.period.fiscal_year, incomeTaxPreview.suggested_inputs)">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path :d="ICONS.search" /></svg>
                    {{ t('accounting.closing.income_tax.return_inputs_fix') }}
                  </RouterLink>
                </template>
                <button v-else-if="incomeTaxPreview.suggested_unavailable.code === PENDING_RESULT_CODE && canResolvePendingResult" type="button" data-test="income-tax-unavailable-decision" class="whitespace-nowrap" :class="btnOutline('primary')" @click="revealProfitDistribution">
                  <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
                  {{ t('accounting.closing.profit_distribution.open') }}
                </button>
                <template v-else-if="incomeTaxPreview.suggested_unavailable.code.startsWith('nonprofit_') && auth.can('accounting')">
                  <p v-if="assessmentHintCodes.includes(incomeTaxPreview.suggested_unavailable.code)" class="text-sm" data-test="income-tax-unavailable-hint">{{ t(incomeTaxPreview.suggested_unavailable.code === 'nonprofit_dppo_sources_incomplete'
                    ? 'accounting.closing.income_tax.nonprofit_sources_hint' : 'accounting.closing.income_tax.nonprofit_assessment_hint') }}</p>
                  <RouterLink data-test="income-tax-unavailable-fix" class="whitespace-nowrap" :class="btnOutline('primary')"
                    :to="{ name: 'accounting-nonprofit-tax', params: { id: periodId }, query: incomeTaxPreview.suggested_unavailable.code === 'nonprofit_dppo_sources_incomplete' ? { findings: '1' } : ASSESSMENT_REFUSED_CODES.includes(incomeTaxPreview.suggested_unavailable.code) ? { verify: '1' } : {} }">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path :d="ICONS.search" /></svg>
                    {{ t(incomeTaxPreview.suggested_unavailable.code === 'nonprofit_dppo_sources_incomplete'
                      ? 'accounting.closing.income_tax.nonprofit_sources_fix' : 'accounting.closing.income_tax.nonprofit_assessment_fix') }}
                  </RouterLink>
                  <RouterLink v-if="incomeTaxPreview.suggested_unavailable.code === 'nonprofit_dppo_sources_incomplete' && auth.can('accounting', 'write')" data-test="income-tax-unavailable-bulk"
                    class="whitespace-nowrap ml-2" :class="btnOutline('primary')" :to="{ name: 'accounting-nonprofit-tax', params: { id: periodId }, query: { findings: '1', bulk: '1' } }">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path :d="ICONS.clipboardCheck" /></svg>
                    {{ t('accounting.closing.income_tax.nonprofit_bulk_fix') }}
                  </RouterLink>
                  <RouterLink v-if="incomeTaxPreview.suggested_unavailable.code === 'nonprofit_dppo_sources_incomplete'" data-test="income-tax-unavailable-dimensions"
                    class="whitespace-nowrap ml-2" :class="btnOutline('neutral')" :to="{ name: 'company-dimensions' }">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path :d="ICONS.settings" /></svg>
                    {{ t('accounting.closing.income_tax.nonprofit_dimensions_fix') }}
                  </RouterLink>
                </template>
              </div>
              <template v-if="incomeTaxPreview.suggested_amount !== null && !incomeTaxPreview.has_finalized_return && incomeTaxPreview.suggested_inputs !== undefined">
                <p class="text-xs text-neutral-500" data-test="income-tax-inputs">{{ incomeTaxPreview.suggested_inputs
                  ? t('accounting.closing.income_tax.inputs_used_' + incomeTaxPreview.suggested_inputs.status, { variant: t('accounting.closing.income_tax.inputs_variant_' + incomeTaxPreview.suggested_inputs.variant, { seq: incomeTaxPreview.suggested_inputs.variant_seq }) })
                  : t('accounting.closing.income_tax.inputs_none') }}</p>
                <div v-if="incomeTaxPreview.suggested_inputs?.problem" class="rounded-md bg-warning-50 px-3 py-2 text-warning-800 space-y-2" data-test="income-tax-inputs-problem">
                  <p>{{ t('accounting.closing.income_tax.inputs_problem', { reason: incomeTaxPreview.suggested_inputs.problem.message }) }}</p>
                  <RouterLink v-if="auth.can('reports')" class="whitespace-nowrap" :class="btnOutline('primary')" :to="incomeTaxReturnRoute(incomeTaxPreview.period.fiscal_year, incomeTaxPreview.suggested_inputs)">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path :d="ICONS.search" /></svg>
                    {{ t('accounting.closing.income_tax.return_inputs_fix') }}
                  </RouterLink>
                </div>
              </template>
              <!-- Uzávěrka zásob (krok 8) je AŽ ZA tímhle krokem, přitom mění náklady:
                   způsobem B se konečný stav zásob odúčtuje z 501/504, takže základ daně
                   po ní může být úplně jiný (i ztráta → zisk). Dokud krok neproběhl, je
                   dopočet z účetnictví předběžný a nesmí vypadat jako hotové číslo. -->
              <div v-if="stockStepPending && !methodA" class="rounded-md bg-warning-50 px-3 py-2 text-warning-800">
                {{ t('accounting.closing.income_tax.stock_pending') }}
              </div>
              <div v-if="incomeTaxPreview.suggested_amount === null && !incomeTaxPreview.suggested_unavailable && !incomeTaxPreview.has_finalized_return" class="text-neutral-500">{{ t('accounting.closing.income_tax.no_return') }}</div>
              <div class="text-xs text-neutral-500">
                341: <span class="font-mono">{{ formatMoney(incomeTaxPreview.balance_341) }}</span> ·
                591: <span class="font-mono">{{ formatMoney(incomeTaxPreview.balance_591) }}</span>
              </div>
              <!-- Daň zaúčtovaná mimo průvodce (ruční zápis, převzatá uzávěrka): krok ji jen potvrdí,
                   nový předpis by ji zdvojil (server ho odmítne). -->
              <div v-if="incomeTaxBookedOutside && step('income_tax')?.status !== 'done'" data-test="income-tax-booked-outside"
                class="rounded-md border border-primary-200 bg-primary-50 dark:bg-primary-500/[0.06] px-3 py-2 text-primary-800 dark:text-primary-200 space-y-2">
                <p>{{ t(incomeTaxPreview.closing_taken_over ? 'accounting.closing.income_tax.booked_taken_over' : 'accounting.closing.income_tax.booked_outside',
                  { amount: formatMoney(incomeTaxPreview.booked_outside_wizard ?? 0) }) }}</p>
                <ul v-if="!incomeTaxPreview.closing_taken_over && incomeTaxPreview.booked_outside_entries?.length" class="text-xs space-y-0.5" data-test="income-tax-outside-entries">
                  <li v-for="e in incomeTaxPreview.booked_outside_entries" :key="e.entry_id">
                    <span class="font-mono">{{ e.document_no ?? `#${e.entry_id}` }}</span> · {{ formatDate(e.entry_date) }}
                    · <span class="font-mono">{{ formatMoney(e.amount) }}</span><span v-if="e.description"> · {{ e.description }}</span>
                  </li>
                </ul>
                <label v-if="!incomeTaxPreview.closing_taken_over && isClosing" class="flex items-start gap-2 text-sm" data-test="income-tax-prior-year">
                  <input v-model="incomeTaxPriorYear" type="checkbox" class="mt-0.5 rounded border-neutral-300 text-primary-600" />
                  <span>{{ t('accounting.closing.income_tax.prior_year_outside') }}</span>
                </label>
                <button v-if="isClosing && auth.canWrite('accounting.periods.close') && !incomeTaxPriorYear" @click="confirmIncomeTaxBooked"
                  :disabled="busy" :class="btnFilled('success')" data-test="income-tax-confirm-booked">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                  {{ t(incomeTaxPreview.closing_taken_over ? 'accounting.closing.income_tax.confirm_taken_over' : 'accounting.closing.income_tax.confirm_booked') }}
                </button>
              </div>
              <div v-else-if="incomeTaxPreview.closing_taken_over && step('income_tax')?.status === 'pending'" data-test="income-tax-taken-over-no-tax"
                class="rounded-md border border-primary-200 bg-primary-50 dark:bg-primary-500/[0.06] px-3 py-2 text-primary-800 dark:text-primary-200">
                {{ t('accounting.closing.income_tax.taken_over_no_tax') }}
              </div>
              <div v-if="incomeTaxPreview.existing_prior_year_outside && step('income_tax')?.status === 'done'" class="text-neutral-600" data-test="income-tax-prior-year-done">
                {{ t('accounting.closing.income_tax.prior_year_outside_done', { amount: formatMoney(incomeTaxPreview.existing_prior_year_outside ?? 0) }) }}
              </div>
              <div v-if="incomeTaxPreview.existing_booked_outside && step('income_tax')?.status === 'done'" class="text-neutral-600" data-test="income-tax-confirmed-outside">
                {{ t('accounting.closing.income_tax.confirmed_outside', { amount: formatMoney(incomeTaxPreview.existing_amount ?? 0) }) }}
              </div>
              <RouterLink :to="{ path: '/accounting/reports/tax-base-adjustments', query: { fiscal_year: incomeTaxPreview.period.fiscal_year } }"
                class="text-primary-600 hover:text-primary-700 hover:underline inline-block">
                {{ t('accounting.closing.income_tax.tax_base_link') }}
              </RouterLink>
              </template>
            </div>
            <div v-if="canBookIncomeTax" class="max-w-xs">
              <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.closing.income_tax.amount') }} (591 / 341)</label>
              <input v-model.number="incomeTaxAmount" type="number" step="0.01" min="0" :disabled="!isClosing"
                class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm text-right font-mono" />
            </div>
            <fieldset v-if="incomeTaxPreview?.activity_required && canBookIncomeTax" class="text-sm" data-test="income-tax-activity">
              <legend class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.closing.income_tax.activity') }}</legend>
              <div class="flex flex-wrap gap-4">
                <label v-for="a in (['main', 'economic'] as const)" :key="a" class="inline-flex items-center gap-2 whitespace-nowrap">
                  <input v-model="incomeTaxActivity" type="radio" :value="a" :disabled="!isClosing" class="border-neutral-300 text-primary-600" />
                  {{ t('accounting.closing.income_tax.activity_' + a) }}
                </label>
              </div>
            </fieldset>
            <div class="flex flex-wrap gap-2 border-t border-neutral-200 pt-3">
              <button v-if="isClosing && canBookIncomeTax" @click="bookIncomeTax" :disabled="busy" :class="btnFilled('primary')" data-test="income-tax-book">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                {{ t('accounting.closing.income_tax.book') }}
              </button>
              <button v-if="isClosing && step('income_tax')?.status === 'pending'" @click="confirmStep('income_tax', 'skipped')" :disabled="busy" :class="btnOutline('neutral')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
                {{ t('accounting.closing.step_skip') }}
              </button>
              <button v-if="isClosing && step('income_tax')?.status !== 'pending' && auth.canWrite('accounting.periods.close')" @click="revertStep('income_tax')" :disabled="busy" :class="btnOutline('danger')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
                {{ t('accounting.closing.revert.button') }}
              </button>
            </div>
            <div v-if="step('income_tax')?.status === 'done'" class="text-sm text-success-600">
              {{ t('accounting.closing.step_done_at', { date: formatDate(step('income_tax')?.done_at) }) }}
            </div>
          </template>
        </template>

        <!-- Zásoby (SKLAD §3.4 — uzávěrka způsobem B) -->
        <template v-else-if="selected === 'stock'">
          <div v-if="state.closing_taken_over && isClosing && step('stock')?.status === 'pending' && auth.canWrite('accounting.periods.close')"
            class="rounded-md border border-primary-200 bg-primary-50 dark:bg-primary-500/[0.06] px-3 py-2 text-sm text-primary-800 dark:text-primary-200 space-y-2" data-test="taken-over-skip-stock">
            <p>{{ t('accounting.closing.taken_over.skip_hint') }}</p>
            <button @click="confirmStep('stock', 'skipped')" :disabled="busy" :class="btnOutline('neutral')">{{ t('accounting.closing.taken_over.skip') }}</button>
          </div>
          <!-- Firma bez skladu v podvojném účetnictví: krok se přeskakuje sám, neblokuje. -->
          <p v-if="!stockRequired" class="text-sm text-neutral-500">
            {{ t('accounting.closing.stock.not_applicable') }}
          </p>
          <div v-else-if="!isClosing && step('stock')?.status === 'pending'" class="text-sm text-neutral-500">
            {{ t('accounting.closing.stock.needs_closing') }}
          </div>
          <template v-else>
            <p v-if="methodA" class="text-sm text-neutral-600">
              {{ t('stock.perpetual.closing') }}
              <RouterLink v-if="auth.canRead('stock')" class="text-primary-700 underline" :to="{ name: 'stock-reports', query: { reconciliation: state.period.ends_on } }">
                {{ t('stock.perpetual.check') }}
              </RouterLink>
            </p>
            <p v-else class="text-sm text-neutral-600">{{ t('accounting.closing.stock.hint') }}</p>
            <dl v-if="methodA && stockPayload?.allowance_totals" class="flex flex-wrap gap-x-6 gap-y-2 text-sm tabular-nums">
              <div v-for="field in (['gross', 'correction', 'net'] as const)" :key="field">
                <dt>{{ t(`stock.allowance.${field}`) }}</dt>
                <dd class="font-medium">{{ formatMoney(stockPayload.allowance_totals[field]) }}</dd>
              </div>
            </dl>
            <p v-if="methodA && stockPayload?.review_note" class="text-sm">{{ stockPayload.review_note }}</p>
            <label v-if="methodA && isClosing" class="block text-sm">
              {{ t('stock.perpetual.review') }}
              <span class="mt-1 block text-neutral-600">{{ t('stock.allowance.closing_note') }}</span>
              <textarea v-model="stockReview" maxlength="1000" rows="2" class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2" />
            </label>

            <template v-if="stockTotals">
              <!-- Konečný stav zásob k rozvahovému dni -->
              <div class="overflow-x-auto">
                <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                  <h3 class="text-sm font-medium text-neutral-700">{{ t('accounting.closing.stock.closing_title') }}</h3>
                  <StockValuationMethodBadge v-if="stockPayload?.valuation_method" :valuation-method="stockPayload.valuation_method" />
                </div>
                <table class="w-full text-sm">
                  <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
                    <tr>
                      <th class="px-3 py-2 text-left font-medium">{{ t('accounting.closing.stock.col_type') }}</th>
                      <th class="px-3 py-2 text-right font-medium w-32">{{ t('accounting.closing.stock.col_qty') }}</th>
                      <th class="px-3 py-2 text-right font-medium w-40">{{ t('accounting.closing.stock.col_value') }}</th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-neutral-100">
                    <tr>
                      <td class="px-3 py-1.5">{{ methodA ? t('stock.perpetual.material') : t('accounting.closing.stock.type_material') }}</td>
                      <td class="px-3 py-1.5 text-right font-mono">{{ stockTotals.closing_qty?.material ?? 0 }}</td>
                      <td class="px-3 py-1.5 text-right font-mono">{{ formatMoney(stockTotals.closing.material) }}</td>
                    </tr>
                    <tr>
                      <td class="px-3 py-1.5">{{ methodA ? t('stock.perpetual.goods') : t('accounting.closing.stock.type_goods') }}</td>
                      <td class="px-3 py-1.5 text-right font-mono">{{ stockTotals.closing_qty?.goods ?? 0 }}</td>
                      <td class="px-3 py-1.5 text-right font-mono">{{ formatMoney(stockTotals.closing.goods) }}</td>
                    </tr>
                    <tr>
                      <td class="px-3 py-1.5">{{ methodA ? t('stock.perpetual.product') : t('accounting.closing.stock.type_product') }}</td>
                      <td class="px-3 py-1.5 text-right font-mono">{{ stockTotals.closing_qty?.product ?? 0 }}</td>
                      <td class="px-3 py-1.5 text-right font-mono">{{ formatMoney(stockTotals.closing.product) }}</td>
                    </tr>
                  </tbody>
                  <tfoot class="text-xs text-neutral-600 border-t-2 border-neutral-200">
                    <tr>
                      <td class="px-3 py-2 font-medium" colspan="2">{{ t('accounting.closing.stock.closing_total') }}</td>
                      <td class="px-3 py-2 text-right font-mono font-semibold">{{ formatMoney(stockClosingTotal) }}</td>
                    </tr>
                  </tfoot>
                </table>
              </div>

              <!-- Inventurní manko / přebytek + rozdíl -->
              <div class="text-sm space-y-1 border-t border-neutral-200 pt-3 max-w-md">
                <div class="flex justify-between">
                  <span class="text-neutral-500">{{ t('accounting.closing.stock.shortage') }}</span>
                  <span class="font-mono text-danger-500">{{ formatMoney(stockShortageTotal) }}</span>
                </div>
                <div class="flex justify-between">
                  <span class="text-neutral-500">{{ t('accounting.closing.stock.surplus') }}</span>
                  <span class="font-mono text-success-600">{{ formatMoney(stockSurplusTotal) }}</span>
                </div>
                <div class="flex justify-between font-medium border-t border-neutral-100 pt-1">
                  <span>{{ t('accounting.closing.stock.net_diff') }}</span>
                  <span class="font-mono" :class="stockNetDiff >= 0 ? 'text-success-600' : 'text-danger-500'">{{ formatMoney(stockNetDiff) }}</span>
                </div>
              </div>

              <!-- Zaúčtované sloty (closing/shortage/surplus) -->
              <div v-if="Object.keys(stockEntryIds).length" class="border-t border-neutral-200 pt-3">
                <h3 class="text-sm font-medium text-neutral-700 mb-2">{{ t('accounting.closing.stock.posted_slots') }}</h3>
                <div class="flex flex-wrap gap-2 text-xs">
                  <RouterLink v-for="(id, slot) in stockEntryIds" :key="slot"
                    :to="{ path: '/accounting/journal', query: { period_id: periodId, source_type: 'closing' } }"
                    class="px-2 py-1 rounded bg-neutral-100 hover:bg-neutral-200 font-mono text-primary-600">
                    {{ t(`accounting.closing.stock.slot_${slot}`) }}: #{{ id }}
                  </RouterLink>
                </div>
              </div>

              <!-- Podklady k ověření (příjemky bez faktury, faktury bez příjemky) -->
              <div v-if="stockWarnings.length" class="border-t border-neutral-200 pt-3 space-y-1">
                <h3 class="text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.closing.stock.warnings_title') }}</h3>
                <div v-for="w in stockWarnings" :key="w.key" class="text-sm text-warning-700 flex items-start gap-2">
                  <span class="text-xs px-1.5 py-0.5 rounded bg-warning-50 shrink-0 font-mono">{{ w.items.length }}</span>
                  <span>{{ w.message }}</span>
                </div>
              </div>
            </template>
            <EmptyState v-else-if="!methodA" dense accent="neutral" icon="warehouse" :title="t('accounting.closing.stock.no_data')" />

            <!-- Akce (manuální — žádné auto-run) -->
            <div class="flex flex-wrap gap-2 border-t border-neutral-200 pt-3">
              <button v-if="isClosing" @click="bookStock" :disabled="busy" :class="btnFilled('primary')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                {{ methodA ? t('stock.perpetual.post') : t('accounting.closing.stock.post') }}
              </button>
              <button v-if="state.can_revert_stock && auth.canWrite('accounting.periods.close')" @click="revertStock" :disabled="busy" :class="btnOutline('danger')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
                {{ methodA ? t('stock.perpetual.revert') : t('accounting.closing.stock.revert') }}
              </button>
            </div>
            <div v-if="step('stock')?.status === 'done'" class="text-sm text-success-600">
              {{ t('accounting.closing.step_done_at', { date: formatDate(step('stock')?.done_at) }) }}
            </div>
            <div v-else-if="step('stock')?.status === 'skipped'" class="text-sm text-neutral-500">
              {{ t('accounting.closing.stock.skipped') }}
            </div>
          </template>
        </template>

        <!-- 6) Uzavření knih -->
        <template v-else-if="selected === 'close_books'">
          <template v-if="step('close_books')?.status === 'done'">
            <div class="text-sm space-y-1">
              <div class="text-success-600 font-medium">{{ t('accounting.closing.close.done') }}</div>
              <div>{{ t('accounting.closing.close.document_no') }}:
                <span class="font-mono font-semibold">{{ closeBooksPayload?.document_no }}</span></div>
              <div v-if="closeBooksPayload?.profit !== undefined">{{ t('accounting.closing.close.profit') }}:
                <span class="font-mono font-semibold">{{ formatMoney(closeBooksPayload.profit) }}</span></div>
              <RouterLink :to="{ path: '/accounting/journal', query: { period_id: periodId, source_type: 'closing' } }"
                class="text-primary-600 hover:text-primary-700 hover:underline inline-block mt-1">
                {{ t('accounting.closing.close.journal_link') }}
              </RouterLink>
            </div>
            <div v-if="closeBooksPayload?.warning || closeBooksPayload?.notes_warning" data-test="close-books-freeze-warning"
              class="rounded-lg border border-warning-200 bg-warning-50 dark:bg-warning-500/[0.06] px-3 py-2 text-sm text-warning-800 dark:text-warning-200 space-y-1">
              <div class="font-medium">{{ t('accounting.closing.close.freeze_warning') }}</div>
              <div v-if="closeBooksPayload?.warning">{{ closeBooksPayload.warning_detail || t('accounting.closing.close.category_freeze_failed') }}</div>
              <div v-if="closeBooksPayload?.notes_warning">{{ closeBooksPayload.notes_warning_detail || t('accounting.closing.close.notes_freeze_failed') }}</div>
            </div>
            <button v-if="state.can_revert_close_books && auth.canWrite('accounting.periods.close')" @click="revertStep('close_books')" :disabled="busy" :class="btnOutline('danger')">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
              {{ t('accounting.closing.revert.close_books') }}
            </button>
          </template>
          <template v-else>
            <p class="text-sm text-neutral-600">{{ t('accounting.closing.close.hint') }}</p>
            <div v-if="!auth.canWrite('accounting.periods.close')" class="text-sm text-neutral-400">{{ t('accounting.periods.admin_only') }}</div>
            <!-- Zašedlé tlačítko bez důvodu je slepá ulička: blokující nález sedí v kroku 1
                 a uživatel u kroku 9 nemá jak zjistit, co mu brání. Vypíšeme ho jmenovitě. -->
            <div v-if="auth.canWrite('accounting.periods.close') && closeBlockedReason"
              class="rounded-md border border-warning-500/30 bg-warning-50 px-3 py-2 text-sm text-warning-800">
              {{ closeBlockedReason }}
              <div v-if="closeBlockedStep || closeBlockedByAssessment" class="mt-2 flex flex-wrap gap-2">
                <RouterLink v-if="closeBlockedByAssessment" data-test="close-goto-assessment" class="whitespace-nowrap" :class="btnOutline('neutral')"
                  :to="{ name: 'accounting-nonprofit-tax', params: { id: periodId }, query: assessmentRefused ? { verify: '1' } : {} }">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevronRight" /></svg>
                  {{ t('accounting.closing.income_tax.nonprofit_assessment_fix') }}
                </RouterLink>
                <button v-if="closeBlockedStep" type="button" @click="selected = closeBlockedStep"
                  :class="btnOutline('neutral')" class="whitespace-nowrap" :data-test="`close-goto-${closeBlockedStep.replace('_', '-')}`">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevronRight" /></svg>
                  {{ t(`accounting.closing.steps.${closeBlockedStep}.title`) }}
                </button>
              </div>
            </div>
            <button v-if="auth.canWrite('accounting.periods.close')" @click="showCloseConfirm = true"
              :disabled="busy || !isClosing || !(state.can_close ?? true) || precheckHasErrors"
              :class="btnFilled('warning')">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.badgeCheck" /></svg>
              {{ t('accounting.closing.close.button') }}
            </button>
          </template>
        </template>

        <!-- 7) Otevření nového roku -->
        <template v-else-if="selected === 'open_next'">
          <template v-if="step('open_next')?.status === 'done'">
            <div class="text-sm space-y-1">
              <div class="text-success-600 font-medium">{{ t('accounting.closing.open.done') }}</div>
              <div v-if="openNextPayload?.opening_source === 'taken_over'" class="text-neutral-600">
                <span class="text-xs px-2 py-0.5 rounded font-medium mr-1" :class="takeoverBadge('match')">{{ t('accounting.closing.opening_takeover.status.match') }}</span>
                {{ t('accounting.closing.opening_takeover.done_taken_over', { count: openNextPayload?.taken_over_accounts ?? 0 }) }}
                <div class="text-xs text-neutral-500">{{ t('accounting.closing.opening_takeover.revert_keeps') }}</div>
              </div>
              <div v-else-if="openNextPayload?.opening_source === 'replaced'" class="text-neutral-600">
                {{ t('accounting.closing.opening_takeover.done_replaced', { reason: openNextPayload?.replace_reason ?? '' }) }}
              </div>
              <div v-if="openNextPayload?.fx_reversal_entry_id" class="text-neutral-500">
                {{ t('accounting.closing.open.fx_reversal_created') }}
              </div>
            </div>
            <button v-if="state.can_revert_open_next && auth.canWrite('accounting.periods.close')" @click="revertStep('open_next')" :disabled="busy" :class="btnOutline('danger')">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
              {{ t('accounting.closing.revert.open_next') }}
            </button>
          </template>
          <template v-else>
            <p class="text-sm text-neutral-600">{{ t('accounting.closing.open.hint') }}</p>
            <p class="text-xs text-neutral-500">{{ t('accounting.closing.open.fx_reversal_note') }}</p>

            <!-- Počáteční stavy dalšího roku: k založení / převzato / rozdíl -->
            <div v-if="openingTakeover" class="border-t border-neutral-200 pt-3 space-y-2">
              <div class="flex flex-wrap items-center gap-2 text-sm">
                <span class="font-medium text-neutral-700">{{ t('accounting.closing.opening_takeover.status_label') }}:</span>
                <span class="text-xs px-2 py-0.5 rounded font-medium" :class="takeoverBadge(openingTakeover.status)">
                  {{ t(`accounting.closing.opening_takeover.status.${openingTakeover.status}`) }}
                </span>
              </div>
              <p class="text-sm text-neutral-600">{{ t(`accounting.closing.opening_takeover.${openingTakeover.status}_hint`) }}</p>
              <p v-if="openingTakeover.status !== 'to_create' && openingTakeover.preliminary" class="text-xs text-warning-700">
                {{ t('accounting.closing.opening_takeover.preliminary') }}
              </p>
              <p v-if="openingTakeover.compare_level === 'account'" class="text-xs text-neutral-500" data-test="opening-takeover-account-level">
                {{ t(openingTakeover.compare_reason === 'opening_without_dimensions' ? 'accounting.closing.opening_takeover.account_level_no_dimensions' : 'accounting.closing.opening_takeover.account_level') }}
              </p>
              <div v-if="openingTakeover.entries.length" class="text-xs text-neutral-500">
                {{ t('accounting.closing.opening_takeover.entries') }}:
                <span v-for="(e, i) in openingTakeover.entries" :key="e.id" class="font-mono">
                  {{ e.document_no || ('#' + e.id) }} ({{ formatDate(e.entry_date) }}){{ i < openingTakeover.entries.length - 1 ? ', ' : '' }}
                </span>
              </div>
              <div v-if="openingTakeover.status === 'mismatch'" class="overflow-x-auto">
                <table class="min-w-full text-sm">
                  <thead>
                    <tr class="text-left text-xs text-neutral-500 border-b border-neutral-200">
                      <th class="py-1 pr-3 font-medium">{{ t('accounting.closing.opening_takeover.col_account') }}</th>
                      <th class="py-1 pr-3 font-medium text-right">{{ t('accounting.closing.opening_takeover.col_expected') }}</th>
                      <th class="py-1 pr-3 font-medium text-right">{{ t('accounting.closing.opening_takeover.col_existing') }}</th>
                      <th class="py-1 font-medium text-right">{{ t('accounting.closing.opening_takeover.col_difference') }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(row, index) in openingTakeover.diff" :key="index" class="border-b border-neutral-100">
                      <td class="py-1 pr-3">
                        <span class="font-mono">{{ row.account_code }}</span>
                        <div v-for="label in row.dimension_labels" :key="label" class="text-xs text-neutral-500">{{ label }}</div>
                        <div v-if="row.cost_center" class="text-xs text-neutral-500">{{ t('accounting.closing.opening_takeover.cost_center') }}: {{ row.cost_center }}</div>
                        <div v-if="row.project_name" class="text-xs text-neutral-500">{{ t('accounting.closing.opening_takeover.project') }}: {{ row.project_name }}</div>
                      </td>
                      <td class="py-1 pr-3 font-mono text-right whitespace-nowrap">{{ formatMoney(row.expected) }}</td>
                      <td class="py-1 pr-3 font-mono text-right whitespace-nowrap">{{ formatMoney(row.existing) }}</td>
                      <td class="py-1 font-mono text-right whitespace-nowrap text-danger-600">{{ formatMoney(row.difference) }}</td>
                    </tr>
                  </tbody>
                </table>
                <p class="text-xs text-neutral-500 mt-1">{{ t('accounting.closing.opening_takeover.compare_note') }}</p>
              </div>
            </div>

            <div v-if="!auth.canWrite('accounting.periods.close')" class="text-sm text-neutral-400">{{ t('accounting.periods.admin_only') }}</div>
            <div v-else class="flex flex-wrap gap-2">
              <button v-if="openingTakeover?.status === 'match'" @click="takeOverOpening"
                :disabled="busy || !canOpenNextStage || !(state.can_open_next ?? true) || step('close_books')?.status !== 'done'"
                :class="[btnFilled('success'), 'whitespace-nowrap']">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                {{ t('accounting.closing.opening_takeover.take_over_button') }}
              </button>
              <button v-else-if="openingTakeover?.status !== 'mismatch'" @click="showOpenConfirm = true"
                :disabled="busy || !canOpenNextStage || !(state.can_open_next ?? true) || step('close_books')?.status !== 'done'"
                :class="[btnFilled('success'), 'whitespace-nowrap']">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.play" /></svg>
                {{ t('accounting.closing.open.button') }}
              </button>
              <button v-if="openingTakeover?.status === 'mismatch'" @click="showReplaceOpening = true"
                :disabled="busy || !canOpenNextStage || !(state.can_open_next ?? true) || step('close_books')?.status !== 'done'"
                :class="[btnOutline('danger'), 'whitespace-nowrap']">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
                {{ t('accounting.closing.opening_takeover.replace_button') }}
              </button>
            </div>
          </template>
        </template>
      </div>
    </div>

    <div v-if="decisionTargetClosed" data-test="decision-target-closed" class="bg-warning-50 border border-warning-500/40 rounded-md p-3 mt-4 text-sm space-y-2">
      <p>{{ t('accounting.closing.profit_distribution.target_closed') }}</p>
      <RouterLink :to="{ name: 'accounting-periods' }" :class="[btnOutline('primary'), 'whitespace-nowrap']">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
        {{ t('accounting.closing.profit_distribution.open_periods') }}
      </RouterLink>
    </div>

    <!-- D10) Rozdělení výsledku hospodaření (nad approved/open/closing obdobím).
         `closing` je tu schválně: kdo zahájil uzávěrku dřív, než rozdělil loňský výsledek,
         se jinak zasekne — uzavření knih blokuje precheck a přerušit uzávěrku po prvních
         zápisech už nejde. -->
    <div v-if="state && ['approved', 'open', 'closing'].includes(state.period.status)" ref="profitDistributionCard"
      data-test="profit-distribution-card" class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-5 mt-4 space-y-3">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h2 class="text-lg font-semibold">{{ t(state.accounting_framework === 'cz_504' ? 'accounting.result504.title' : 'accounting.closing.profit_distribution.title') }}</h2>
          <p v-if="state.accounting_framework !== 'cz_504'" class="text-sm text-neutral-500 mt-0.5">{{ t('accounting.closing.profit_distribution.description') }}</p>
        </div>
        <button v-if="!showProfitDistribution" @click="openProfitDistribution" :disabled="busy" :class="btnOutline('primary')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
          {{ t('accounting.closing.profit_distribution.open') }}
        </button>
      </div>

      <div v-if="pdBlocked" data-test="profit-distribution-blocked" class="bg-warning-50 border border-warning-500/40 rounded-md p-3 text-sm space-y-2">
        <p>{{ pdBlocked.message }}</p>
        <RouterLink :to="pdBlocked.to" :class="[btnOutline('primary'), 'whitespace-nowrap']">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
          {{ pdBlocked.label }}
        </RouterLink>
      </div>
      <ResultDecision504 v-if="showProfitDistribution && pd504Preview" :period-id="periodId" :initial="pd504Preview" :can-write="auth.canWrite('accounting.periods.close')" @updated="onResultDecisionUpdated" />
      <template v-if="showProfitDistribution && pdPreview">
        <div class="text-sm flex flex-wrap gap-x-6 gap-y-1">
          <div>{{ t('accounting.closing.profit_distribution.target_period') }}: <strong>{{ fiscalPeriodLabel(pdPreview.target_period.fiscal_year) }}</strong></div>
          <div>431: <strong class="font-mono">{{ formatMoney(pdPreview.balance_431) }}</strong></div>
          <div :class="pdPreview.is_loss ? 'text-danger-600' : 'text-success-600'">
            {{ pdPreview.is_loss ? t('accounting.closing.profit_distribution.loss') : t('accounting.closing.profit_distribution.available') }}:
            <strong class="font-mono">{{ formatMoney(Math.abs(pdPreview.available_profit)) }}</strong>
          </div>
          <div v-if="!pdPreview.is_loss">
            {{ t('accounting.closing.profit_distribution.resources_limit') }}:
            <strong class="font-mono">{{ formatMoney(pdPreview.distributable_resources) }}</strong>
          </div>
        </div>
        <p v-if="pdPreview.source === 'opening'" class="text-xs text-neutral-500" data-test="profit-distribution-opening-source">
          {{ t('accounting.closing.profit_distribution.opening_source', { year: fiscalPeriodLabel(pdPreview.source_fiscal_year) }) }}
        </p>

        <div v-if="pdPreview.existing_entry_id" class="text-sm text-warning-600 flex items-center gap-2">
          {{ t('accounting.closing.profit_distribution.already_booked') }}
          <button v-if="auth.canWrite('accounting.periods.close')" @click="revertProfitDistribution" :disabled="busy"
            class="cursor-pointer text-danger-500 hover:text-danger-600 font-medium">
            {{ t('accounting.closing.revert.button') }}
          </button>
        </div>

        <template v-else>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 max-w-lg">
            <div>
              <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.closing.profit_distribution.decision_date') }}</label>
              <DateInput v-model="pdDecisionDate" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
            </div>
            <div>
              <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.closing.profit_distribution.withholding_rate') }}</label>
              <input v-model.number="pdWithholdingRate" type="number" step="0.01" min="0" max="1"
                class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm text-right font-mono" />
            </div>
          </div>

          <div class="space-y-2">
            <p class="text-xs text-neutral-500">{{ t('accounting.closing.profit_distribution.shareholder_row_hint') }}</p>
            <div v-for="(a, i) in pdAllocations" :key="i" class="flex flex-wrap items-end gap-2">
              <div>
                <label class="block text-xs text-neutral-500 mb-0.5">{{ t('accounting.closing.profit_distribution.col_account') }}</label>
                <input v-model="a.account_code" :list="`${pageId}-pd-coa-options`" type="text"
                  class="w-24 h-9 px-2 border border-neutral-300 rounded-md text-sm font-mono" />
              </div>
              <div>
                <label class="block text-xs text-neutral-500 mb-0.5">{{ t('accounting.closing.profit_distribution.col_kind') }}</label>
                <select v-model="a.kind" class="h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface">
                  <option value="retained">{{ t('accounting.closing.profit_distribution.kind.retained') }}</option>
                  <option value="fund">{{ t('accounting.closing.profit_distribution.kind.fund') }}</option>
                  <option value="shares">{{ t('accounting.closing.profit_distribution.kind.shares') }}</option>
                  <option value="loss_coverage">{{ t('accounting.closing.profit_distribution.kind.loss_coverage') }}</option>
                </select>
              </div>
              <div>
                <label class="block text-xs text-neutral-500 mb-0.5">{{ t('accounting.closing.profit_distribution.col_amount') }}</label>
                <input v-model.number="a.amount" type="number" step="0.01" min="0"
                  class="w-36 h-9 px-2 border border-neutral-300 rounded-md text-sm text-right font-mono" />
              </div>
              <button @click="removeAllocation(i)" :disabled="pdAllocations.length <= 1"
                class="cursor-pointer h-9 px-2 text-danger-500 hover:text-danger-600 disabled:opacity-30">✕</button>
            </div>
            <datalist :id="`${pageId}-pd-coa-options`">
              <option v-for="a in pickableAccounts" :key="a.id" :value="a.account_code">{{ a.account_code }} - {{ a.name }}</option>
            </datalist>
            <button @click="addAllocation" :class="btnOutline('neutral')">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
              {{ t('accounting.closing.profit_distribution.add_allocation') }}
            </button>
          </div>

          <div class="text-sm border-t border-neutral-200 pt-2">
            {{ t('accounting.closing.profit_distribution.sum') }}: <strong class="font-mono">{{ formatMoney(pdSum) }}</strong>
            <span class="mx-2 text-neutral-300">·</span>
            {{ t('accounting.closing.profit_distribution.remaining') }}:
            <strong class="font-mono" :class="Math.abs(pdRemaining) < 0.005 ? 'text-success-600' : 'text-danger-600'">{{ formatMoney(pdRemaining) }}</strong>
          </div>

          <button v-if="auth.canWrite('accounting.periods.close')" @click="runProfitDistribution" :disabled="busy || Math.abs(pdRemaining) >= 0.005" :class="btnFilled('primary')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ t('accounting.closing.profit_distribution.book') }}
          </button>
        </template>
      </template>
    </div>

    <!-- Confirm modal: uzavření knih -->
    <div v-if="showCloseConfirm" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
      <div class="bg-surface rounded-xl shadow-lg max-w-md w-full p-5">
        <h3 class="text-lg font-semibold mb-3">{{ t('accounting.closing.close.confirm_title') }}</h3>
        <p class="text-sm text-neutral-600 mb-4">
          {{ t('accounting.closing.close.confirm_text', { date: formatDate(state?.period.ends_on), year: fiscalPeriodLabel(state?.period.fiscal_year) }) }}
        </p>
        <div class="flex justify-end gap-2">
          <button @click="showCloseConfirm = false" :class="btnOutline('neutral')">
            {{ t('common.cancel') }}
          </button>
          <button @click="closeBooks()" :disabled="busy" :class="btnFilled('warning')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.badgeCheck" /></svg>
            {{ t('accounting.closing.close.button') }}
          </button>
        </div>
      </div>
    </div>

    <!-- EP-10b: override modal — uzavření přes nezaúčtované doklady s doloženým důvodem -->
    <div v-if="showUnpostedOverride" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
      <div class="bg-surface rounded-xl shadow-lg max-w-md w-full p-5">
        <h3 class="text-lg font-semibold mb-2">{{ t('accounting.closing.close.override_title') }}</h3>
        <p v-if="unpostedMessage" class="text-sm text-neutral-700 mb-2" data-test="unposted-message">{{ unpostedMessage }}</p>
        <p class="text-sm text-neutral-600 mb-3">{{ t('accounting.closing.close.unposted_fix_text') }}</p>
        <div class="flex flex-wrap gap-2 mb-3">
          <RouterLink :to="{ name: 'manual-posting-queue' }" :class="btnFilled('primary')" class="whitespace-nowrap" data-test="unposted-queue">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.clipboardCheck" /></svg>
            {{ t('accounting.closing.close.unposted_open_queue') }}
          </RouterLink>
          <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" data-test="unposted-checks"
            @click="showUnpostedOverride = false; selected = 'precheck'">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.doc" /></svg>
            {{ t('accounting.closing.close.unposted_show_list') }}
          </button>
        </div>
        <template v-if="auth.canWrite('accounting.periods.close_override')">
          <p class="text-sm text-neutral-600 mb-3">{{ t('accounting.closing.close.override_text') }}</p>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.closing.close.override_reason') }}</label>
          <textarea v-model="overrideReason" rows="3" maxlength="500"
            :placeholder="t('accounting.closing.close.override_reason_ph')"
            class="w-full px-2 py-1.5 border border-neutral-300 rounded-md text-sm bg-surface"></textarea>
        </template>
        <div class="flex justify-end gap-2 mt-4">
          <button @click="showUnpostedOverride = false" :class="btnOutline('neutral')">
            {{ t('common.cancel') }}
          </button>
          <button v-if="auth.canWrite('accounting.periods.close_override')" @click="closeBooks(true)" :disabled="busy || !overrideReason.trim()" :class="btnFilled('danger')">
            {{ t('accounting.closing.close.override_button') }}
          </button>
        </div>
      </div>
    </div>

    <!-- Confirm modal: otevření nového roku -->
    <div v-if="showOpenConfirm" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
      <div class="bg-surface rounded-xl shadow-lg max-w-md w-full p-5">
        <h3 class="text-lg font-semibold mb-3">{{ t('accounting.closing.open.confirm_title') }}</h3>
        <p class="text-sm text-neutral-600 mb-4">
          {{ t('accounting.closing.open.confirm_text', { year: nextPeriodLabel }) }}
        </p>
        <div class="flex justify-end gap-2">
          <button @click="showOpenConfirm = false" :class="btnOutline('neutral')">
            {{ t('common.cancel') }}
          </button>
          <button @click="openNext" :disabled="busy" :class="btnFilled('success')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.play" /></svg>
            {{ t('accounting.closing.open.button') }}
          </button>
        </div>
      </div>
    </div>

    <!-- Náhrada převzatých počátečních stavů vypočtenými — výslovná volba s důvodem -->
    <div v-if="showReplaceOpening" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
      <div class="bg-surface rounded-xl shadow-lg max-w-md w-full p-5">
        <h3 class="text-lg font-semibold mb-2">{{ t('accounting.closing.opening_takeover.replace_title') }}</h3>
        <p class="text-sm text-neutral-600 mb-3">{{ t('accounting.closing.opening_takeover.replace_text') }}</p>
        <label :for="`${pageId}-replace-opening-reason`" class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.closing.opening_takeover.replace_reason') }}</label>
        <textarea :id="`${pageId}-replace-opening-reason`" v-model="replaceOpeningReason" rows="3" maxlength="500"
          :placeholder="t('accounting.closing.opening_takeover.replace_reason_ph')"
          class="w-full px-2 py-1.5 border border-neutral-300 rounded-md text-sm bg-surface"></textarea>
        <div class="flex flex-wrap justify-end gap-2 mt-4">
          <button @click="showReplaceOpening = false" :class="[btnOutline('neutral'), 'whitespace-nowrap']">
            {{ t('common.cancel') }}
          </button>
          <button @click="replaceTakenOverOpening" :disabled="busy || !replaceOpeningReason.trim()" :class="[btnFilled('danger'), 'whitespace-nowrap']">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
            {{ t('accounting.closing.opening_takeover.replace_confirm') }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
