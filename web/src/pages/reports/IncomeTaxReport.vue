<script setup lang="ts">
import AiAssistantContextButton from '@/components/ai/AiAssistantContextButton.vue'
import { assistantOrigin } from '@/utils/aiAssistantContext'
import { ref, reactive, onMounted, watch, computed, nextTick, useId } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { taxReturnApi, type TaxpayerType, type TaxReturnVariant, type TaxReturnState, type InsuranceSummary, type AdvanceSchedule, type AdvanceGeneratedCounts, type AdvanceOverride, type AdvancePeriodicity, type AdvanceKind, type TaxReturnProjection, type TaxReturnAddbackSuggestion, type TaxReturnDeductionSuggestion, type ReconcileResult, type ReconcileDiff, type FiledImportResult, type FiledImportConflict, type TaxReturnBankAccount, type PreFinalizeCheck } from '@/api/taxReturn'
import { apiErrorMessage, apiErrorCode, accountingPeriodRoute } from '@/api/errors'
import { formatMoney, formatDate } from '@/composables/useFormat'
import { useYearOptions } from '@/composables/useYearOptions'
import { confirmDialog as confirm, confirmDiscardChanges } from '@/composables/useConfirmDialog'
import { fiscalPeriodFromQuery } from '@/composables/useReportPeriodQuery'
import { currentAppYear, useTaxYear } from '@/composables/useTaxYear'
import { useReturnRefresh } from '@/composables/useReturnRefresh'
import { useToast } from '@/composables/useToast'
import { accountingApi, type AccountingPeriod } from '@/api/accounting'
import { clientsApi } from '@/api/clients'
import { useSupplierStore } from '@/stores/supplier'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import { useAuthStore } from '@/stores/auth'
import EmptyState from '@/components/ui/EmptyState.vue'
import { itemKey } from '@/utils/itemKey'
import TaxDateInput from '@/components/tax/TaxDateInput.vue'
import DppoDeductions from '@/components/tax/DppoDeductions.vue'
import DppoForeignIncome from '@/components/tax/DppoForeignIncome.vue'
import InvalidReturnInputs from '@/components/tax/InvalidReturnInputs.vue'
import AdvancePaymentForm from '@/components/tax/AdvancePaymentForm.vue'
import AdvanceRebuildFailures from '@/components/tax/AdvanceRebuildFailures.vue'
import { useAdvanceRebuildFailures } from '@/composables/useAdvanceRebuildFailures'
import TaxLossLedger from '@/components/tax/TaxLossLedger.vue'
import TaxAmountInput from '@/components/tax/TaxAmountInput.vue'
import { amountProblem, returnAmountFields, RETURN_ROW_FIELDS, type AmountKind } from '@/utils/taxReturnAmounts'
import ClosingEntriesMisclassified from '@/components/accounting/ClosingEntriesMisclassified.vue'
import { taxApi, type TaxProfile, type TaxActivity, type TaxChild, type SpouseClaim, type OsvcMonth, type TaxFamilyIdentity, type TaxFamilyReveal } from '@/api/tax'
import { useRejectedFields } from '@/composables/useRejectedFields'
import { useUnsavedGuard } from '@/composables/useUnsavedGuard'
import { taxEvidenceApi, type TaxEvidenceClosing, type TaxEvidenceAdjustment } from '@/api/taxEvidence'
import { downloadApiFile } from '@/utils/downloadFile'
import { PENDING_RESULT_CODE, resultDecisionLink } from '@/utils/resultDecisionLink'
import { btnOutline, btnFilled, BTN_DISABLED_NOTE, ICONS } from '@/components/ui/buttonStyles'
import { closingProjectionLabelKey, closingProjectionSource, closingProjectionWarningLabelKey, type ClosingProjectionWarning } from '@/utils/closingProjection'
import { fiscalPeriodLabel, fiscalPeriodYear, compareFiscalPeriods, adjacentFiscalPeriod } from '@/utils/accountingPeriod'

const { t, te } = useI18n()
const route = useRoute()
const ownPath = route.path
const router = useRouter()
const supplierStore = useSupplierStore()
const auth = useAuthStore()
const toast = useToast()

// Přiznání se podává za uzavřený rok.
const year = useTaxYear(() => currentAppYear() - 1, true)
const yearOptions = useYearOptions('combined', year)

// Účetní období (pro DPPO nabízíme reálná období vč. hospodářského roku, label 2025/2026).
// Rozlišovacím znakem hospodářského roku (§3/2 ZoÚ) není „začíná 1. ledna?", ale zda období
// končí 31. 12.: hospodářský rok začíná 1. dnem měsíce ≠ leden, takže vždy končí posledním dnem
// předcházejícího měsíce, nikdy 31. 12. Zkrácené první období (vznik firmy → 31. 12.) je naopak
// pořád kalendářní rok, jen kratší. Shodné kritérium jako back-end — FiscalCalendar::isFiscalYearShape()
// a TaxReturnService (typ_zo='a').
const periods = ref<AccountingPeriod[]>([])
function periodLabel(p: AccountingPeriod): string {
  // Dvě období v témže roce (změna účetního roku, likvidace) rozliší jen skutečné hranice.
  if (periods.value.some(o => o.id !== p.id && fiscalPeriodYear(o.fiscal_year) === fiscalPeriodYear(p.fiscal_year))) {
    return `${fiscalPeriodLabel(p.fiscal_year)} (${formatDate(p.starts_on)} – ${formatDate(p.ends_on)})`
  }
  const isCalendar = p.ends_on.slice(5) === '12-31'
  return isCalendar ? String(p.fiscal_year) : `${p.fiscal_year}/${p.fiscal_year + 1}`
}
const yearSelectOptions = computed<{ value: number; label: string }[]>(() => {
  if (type.value === 'po' && periods.value.length > 0) {
    const options = [...periods.value]
      .sort((a, b) => compareFiscalPeriods(b.fiscal_year, a.fiscal_year))
      .map(p => ({ value: p.fiscal_year, label: periodLabel(p) }))
    const requestedYear = fiscalPeriodFromQuery(route.query.year)
    if (requestedYear !== null && !options.some(option => option.value === requestedYear)) {
      options.push({ value: requestedYear, label: fiscalPeriodLabel(requestedYear) })
    }
    return options
  }
  // Druhé období roku je jen u právnických osob, fyzická osoba podává za kalendářní rok.
  // U právnické osoby se do načtení období drží rok z odkazu, i když jde o druhé období (20262).
  const years = new Set(yearOptions.value.map(y => type.value === 'po' && y === year.value ? y : fiscalPeriodYear(y)))
  return [...years].map(y => ({ value: y, label: fiscalPeriodLabel(y) }))
})

const supplierType: TaxpayerType = supplierStore.currentSupplier?.taxpayer_type === 'po' ? 'po' : 'fo'
const type = ref<TaxpayerType>(route.query.type === 'po' ? 'po' : supplierType)
watch(() => route.query.type, requested => { if (requested === 'po') type.value = 'po' })
const variant = ref<TaxReturnVariant>('radne')
// Pořadí dodatečného přiznání (E8): 0 = auto (poslední existující / založí č. 1).
const dodatecneSeq = ref(0)
interface RequestedReturn { variant: TaxReturnVariant; seq: number }
/** Přiznání z adresy (`variant`, u dodatečného i `seq`). Neplatná hodnota znamená řádné, neplatné pořadí poslední existující. */
function returnFromQuery(): RequestedReturn {
  const { variant: kind, seq } = route.query
  if (kind === 'opravne') return { variant: 'opravne', seq: 0 }
  if (kind !== 'dodatecne') return { variant: 'radne', seq: 0 }
  return { variant: 'dodatecne', seq: typeof seq === 'string' && /^[1-9]\d{0,2}$/.test(seq) ? Number(seq) : 0 }
}
// Přiznání z adresy se otevře, až řádné přiznání potvrdí, že existuje: samotné čtení by na serveru založilo nový koncept.
let requestedReturn: RequestedReturn | null = returnFromQuery()
if (requestedReturn.variant === 'radne') requestedReturn = null
/** Přepne na přiznání z adresy; `true` = načte se místo právě načteného řádného. */
function openRequestedReturn(loaded: TaxReturnState): boolean {
  const requested = requestedReturn
  requestedReturn = null
  if (!requested || variant.value !== 'radne') return false
  if (!loaded.available_variants.some(v => v.variant === requested.variant && (requested.seq === 0 || v.variant_seq === requested.seq))) {
    toast.warning(t('taxReturn.requested_missing', { variant: requested.seq ? t('taxReturn.dodatecne_nth', { n: requested.seq }) : t('taxReturn.variant_' + requested.variant) }))
    writeReturnQuery()
    return false
  }
  dodatecneSeq.value = requested.seq
  variant.value = requested.variant
  return true
}
/** Zapíše otevřené přiznání do adresy, aby ho obnovení stránky ani přepnutí záložky nezaměnilo za jiné. */
function writeReturnQuery() {
  if (requestedReturn || route.path !== ownPath) return
  const { variant: _variant, seq: _seq, ...query } = route.query
  if (variant.value !== 'radne') query.variant = variant.value
  if (variant.value === 'dodatecne' && dodatecneSeq.value > 0) query.seq = String(dodatecneSeq.value)
  if (query.variant === _variant && query.seq === _seq) return
  // Souběžná změna roku zapisuje adresu taky a tenhle zápis by ji zrušil.
  void Promise.resolve(router.replace({ query: { ...query, year: String(year.value) } })).catch(() => {})
}
function seqParam(): number | undefined {
  return variant.value === 'dodatecne' ? dodatecneSeq.value : undefined
}

const state = ref<TaxReturnState | null>(null)
const loading = ref(false)

// #13: zdaňovací období, za které se náhled skutečně počítá (starts_on..ends_on z podkladů).
// Výběr roku ukazuje jen „2025", ale VH se sčítá za konkrétní účetní období — u firmy
// vzniklé v průběhu roku (zkrácené první období) nebo hospodářského roku by se rok v hlavě
// dal snadno splést s jiným obdobím. Datumový rozsah dělá zobrazený rok jednoznačným.
const podkladyPeriod = computed<{ starts_on: string; ends_on: string } | null>(() => {
  const p = (state.value?.podklady as Record<string, unknown> | undefined)?.period as
    { starts_on: string; ends_on: string } | null | undefined
  return p ?? null
})
const saving = ref(false)
/** Pokusy o zápis přiznání. I neúspěšné uložení mohlo změnit profil, načtení z jeho průběhu proto neplatí. */
let savingRuns = 0
watch(saving, (running) => { if (running) savingRuns++ }, { flush: 'sync' })
const error = ref('')
// Kód zobrazené chyby: chyby DPPO neziskové organizace (504) mají cestu do sekce DPPO neziskové.
const errorCode = ref('')
/** Hláška a kód vždy z téže chyby: podle kódu se nabízí proklik na nápravu. */
function showError(e: unknown, fallback?: string) {
  error.value = apiErrorMessage(e, fallback)
  errorCode.value = apiErrorCode(e)
}
// Znovu načíst přiznání má smysl jen tam, kde se na serveru opravdu změnilo. Stejný stav 409 mají i chyby výpočtu
// (neaktuální posouzení, nedostatečná ztráta, změněná alokace) a souběh (`tax_return_busy`, akci stačí zopakovat); u nich by načtení zahodilo rozepsané vstupy i hlášku.
const RETURN_CHANGED = new Set(['version_conflict', 'return_finalized', 'already_final', 'not_final', 'nonprofit_dppo_filing_proof_changed'])
function needsReload(e: unknown): boolean {
  return RETURN_CHANGED.has(apiErrorCode(e))
}
// Důvody, které nezávisí na rozepsaných vstupech a opravují se na jiné stránce: po návratu se ověří novým výpočtem.
// Jen kódy, které vyhodí i předfinalizační kontrola. Důvody až z finalizace (úplnost přílohy) nebo ze vstupů by smazala neprávem.
const FIXED_ELSEWHERE = new Set([PENDING_RESULT_CODE, 'nonprofit_dppo_sources_incomplete', 'nonprofit_dppo_assessment_required',
  'nonprofit_dppo_j6_receipt_invalid', 'nonprofit_dppo_legal_profile_required', 'nonprofit_dppo_profile_conflict',
  'nonprofit_dppo_statement_reconciliation_failed', 'nonprofit_tax_joint_changed', 'nonprofit_tax_account_changed',
  'nonprofit_tax_origin_ambiguous', 'nonprofit_tax_origin_cycle', 'nonprofit_tax_funding_changed', 'nonprofit_tax_paged_history_required'])
// Při chybě výpočtu stav přiznání není; období pro odkazy neziskové organizace určuje zvolený účetní rok.
const nonprofitPeriodId = computed(() => periods.value.find(p => p.fiscal_year === year.value)?.id)
// Uložení ani finalizace při chybě výpočtu vstupy neuloží: u načteného přiznání se oprava otevře vedle, aby o ně uživatel nepřišel.
const nonprofitLinkTarget = computed(() => state.value ? '_blank' : undefined)
// Snížení se upravuje v přehledu DPPO neziskové organizace, ten pracuje jen s řádným přiznáním.
const reductionRoute = computed(() => variant.value === 'radne' && auth.canRead('accounting')
  ? { name: 'accounting-nonprofit-dppo', query: nonprofitPeriodId.value ? { period: String(nonprofitPeriodId.value) } : { year: String(year.value) } }
  : undefined)

// Editovatelná kopie ručních vstupů (draft) + dirty tracking.
const inputs = reactive<Record<string, any>>({})
const dirty = ref(false)
// Obsah při načtení. `dirty` zapne už samotné naplnění formuláře, skutečné rozepsané změny pozná jen porovnání.
let loadedInputs = ''
let loadedProfile = ''
function unreadableCount(): number {
  // Označení odebraných řádků v sadách zůstává, počítají se jen řádky ve formuláři.
  const rows = new Set(Object.entries(RETURN_ROW_FIELDS[type.value]).flatMap(([list, fields]) =>
    ((inputs[list] ?? []) as AmountRow[]).flatMap(item => Object.keys(fields).map(field => rowKey(item, field)))))
  const items = (['donation_items', 'manual_increase_items', 'manual_decrease_items'] as const)
    .flatMap(list => ((inputs[list] ?? []) as object[]).filter(item => unreadableItems.has(item)))
  return unreadableDates.size + items.length + unreadableProfile().length
    + [...unreadableFields].filter(key => !key.startsWith('profile:') && (!key.startsWith('row:') || rows.has(key))).length
}
function hasUnsavedEdits(): boolean {
  // Nečitelný text hodnotu nezmění, ale obnova dat by ho zahodila.
  return unreadableCount() > 0 || JSON.stringify(inputsToSave()) !== loadedInputs || (type.value === 'fo' && JSON.stringify(profile) !== loadedProfile)
}
const profile = reactive<Partial<TaxProfile>>({})
const profileDirty = ref(false)
const { rejectFields, rejectedError, clearRejected } = useRejectedFields(() => profile)
const { rejectFields: rejectInputs, rejectedError: inputRejected, clearRejected: clearInputsRejected } = useRejectedFields(() => inputs)
const closing = ref<TaxEvidenceClosing | null>(null)
const { rejectFields: rejectClosing, rejectedError: closingRejected, clearRejected: clearClosingRejected } = useRejectedFields(() => closing.value)
let loadedClosing = ''
function setClosing(loaded: TaxEvidenceClosing | null) {
  closing.value = loaded
  loadedClosing = JSON.stringify(loaded)
  clearClosingRejected()
  unreadableClosingFields.clear()
}
function hasUnsavedClosing(): boolean {
  return unreadableClosingDates.size > 0 || unreadableClosingAmounts() || JSON.stringify(closing.value) !== loadedClosing
}
const closingBusy = ref(false)
const closingChecks = ['cash_journal_reviewed', 'non_cash_reviewed', 'fixed_assets_inventoried',
  'inventory_inventoried', 'receivables_inventoried', 'liabilities_inventoried',
  'high_value_purchases_reviewed', 'transition_reviewed', 'foreign_exchange_reviewed']
const closingBalanceKeys = ['fixed_assets', 'cash', 'bank', 'inventory', 'receivables',
  'other_assets', 'liabilities', 'reserves', 'depreciation']

// Zálohy a rozhodnutí FÚ mají vlastní záložky — schované v Exportu je nikdo nenašel.
const TABS = ['podklady', 'upravy', 'nahled', 'export', 'zalohy', 'rozhodnuti'] as const
type TabKey = typeof TABS[number]
function normalizeTab(v: unknown): TabKey {
  return TABS.includes(v as TabKey) ? (v as TabKey) : 'podklady'
}
const activeTab = ref<TabKey>(normalizeTab(route.query.tab))
watch(() => route.query.tab, v => { activeTab.value = normalizeTab(v) })
// Rozhodnutí FÚ o zálohách podle §174 DŘ je jen věc právnických osob.
const visibleTabs = computed<readonly TabKey[]>(() =>
  type.value === 'po' ? TABS : TABS.filter(k => k !== 'rozhodnuti'),
)

function switchTab(tab: TabKey) {
  router.replace({ query: { ...route.query, tab } })
}

// DPPO bez účetního období: druhá cesta z blokujícího nálezu vede k převzetí přiznání podaného jinde (záložka Export).
const filedImportBox = ref<HTMLElement | null>(null)
async function goToFiledImport() {
  activeTab.value = 'export'
  switchTab('export')
  await nextTick()
  filedImportBox.value?.scrollIntoView?.({ behavior: 'smooth', block: 'start' })
}

// Předfinalizační kontroly: každý nález má v UI cestu k opravě. Profil, činnosti, rodina
// a roční uzávěrka se upravují na záložce Úpravy, nálezy podkladů v peněžním deníku
// (jeden pohyb rovnou se zaměřeným řádkem).
const PROFILE_CHECKS = new Set(['dpfo_activities', 'dpfo_expense_mode_mixed', 'dpfo_children', 'dpfo_spouse', 'osvc_month_statuses', 'tax_evidence_closing', 'dpfo_expense_mode'])
const CASH_JOURNAL_CHECKS = new Set(['cash_journal', 'cash_journal_error', 'bank_allocation_exceeds_movement', 'bank_allocation_below_movement', 'orphan_bank_payments', 'fx_rate_missing'])
function checkTitle(key: string): string {
  return te('taxReturn.check_' + key) ? t('taxReturn.check_' + key) : t('taxReturn.check_dpfo_source')
}
function cashJournalLink(c: { key: string, value?: Record<string, unknown> | null }) {
  const sources = (c.value?.sources as Array<{ source_type: string, source_id: number }> | undefined) ?? []
  const query: Record<string, string> = { year: String(year.value) }
  if (Number(c.value?.count ?? 0) === 1 && sources[0]) {
    query.source_type = sources[0].source_type
    query.source_id = String(sources[0].source_id)
  } else if (c.key === 'cash_journal') {
    query.classification = 'nezarazeno'
  }
  return { name: 'tax-evidence-cash-journal', query }
}

const isFinal = computed(() => state.value?.return.status === 'final')
const computed_ = computed(() => state.value?.computed)
const exportWarning = ref('')
// Poslední známá daň nebo ztráta se od posledního zobrazení změnila. Uložení proběhlo, nejde o chybu.
const knownChanged = ref(false)
const warnings = computed(() => [...(state.value?.warnings ?? []), ...(exportWarning.value ? [exportWarning.value] : [])])
const taxLosses = computed(() => (state.value as any)?.tax_losses ?? { losses: [], available_total: 0, suggested: 0, carry_years: 5 })

// Feature 1 — projekce závěrkových operací do VH (jen DPPO; null, když nic nezaúčtovaného nečeká).
const projection = computed<TaxReturnProjection | null>(() => (computed_.value as any)?.projection ?? null)
const projectionPeriodId = computed<number | null>(() => Number((state.value?.podklady as any)?.period?.id ?? 0) || null)
// Kroky uzávěrky, jejichž náhled selhal: projekce VH a daně je bez nich neúplná.
const projectionWarnings = computed<ClosingProjectionWarning[]>(() =>
  ((state.value?.podklady as any)?.closing_projection?.warnings as ClosingProjectionWarning[] | undefined) ?? [])
function projectionWarningLabel(w: ClosingProjectionWarning): string {
  const key = closingProjectionWarningLabelKey(w.source)
  return key ? t(key) : w.source
}
// Feature 2 — auto-návrhy připočitatelných / odečitatelných položek k ověření účetní.
const addbackSuggestions = computed<TaxReturnAddbackSuggestion[]>(() =>
  ((state.value?.podklady as any)?.suggestions?.addbacks as TaxReturnAddbackSuggestion[]) ?? [])
const deductionSuggestions = computed<TaxReturnDeductionSuggestion[]>(() =>
  ((state.value?.podklady as any)?.suggestions?.deductions as TaxReturnDeductionSuggestion[]) ?? [])
const hasSuggestions = computed(() =>
  type.value === 'po' && (addbackSuggestions.value.length > 0 || deductionSuggestions.value.length > 0 || (taxLosses.value.suggested ?? 0) > 0))

// Volba bankovního účtu pro vrácení přeplatku (VetaNP) — appka dřív vybírala za
// poplatníka (první aktivní CZK účet); `bank_accounts` je nabídka, `bank_account` je
// efektivně použitý účet (výchozí, nebo dřívější `inputs.bank_account_id`).
const bankAccountOptions = computed<TaxReturnBankAccount[]>(() =>
  ((state.value?.podklady as any)?.bank_accounts as TaxReturnBankAccount[]) ?? [])
const effectiveBankAccount = computed<TaxReturnBankAccount | null>(() =>
  ((state.value?.podklady as any)?.bank_account as TaxReturnBankAccount | null) ?? null)
function bankAccountLabel(acc: TaxReturnBankAccount): string {
  const parts = [acc.account_number, acc.bank_code].filter(Boolean).join('/')
  return acc.bank_name ? `${parts} - ${acc.bank_name}` : parts
}

// Číselník druhů ostatních příjmů §10 (sloupec 1 a 5 Přílohy č. 2). Jediný zdroj pravdy
// je backend (Section10Codebook) — formulář si seznam písmen nedrží vlastní, aby se
// nemohly rozejít.
const section10Kinds = computed<{ code: string; label: string }[]>(() =>
  ((state.value?.podklady as any)?.section10_codebook?.kinds as { code: string; label: string }[]) ?? [])
const section10Codes = computed<{ code: string; label: string }[]>(() =>
  ((state.value?.podklady as any)?.section10_codebook?.codes as { code: string; label: string }[]) ?? [])
// Mzdy (Příloha č. 1, kc_dpfmz18) — co nabídla mzdová agenda; ruční vstup ji přebíjí.
const payrollGrossSuggested = computed<number | null>(() => {
  const v = (state.value?.podklady as any)?.payroll_gross
  return typeof v === 'number' ? v : null
})

// E10 — předfinalizační kontrolní checklist.
const prefinalize = computed(() => state.value?.prefinalize_check ?? null)
function checkTone(c: { ok: boolean; severity: string; na?: boolean }): string {
  if (c.na) return 'bg-neutral-50 text-neutral-500 border-neutral-200'
  if (c.ok) return 'bg-success-50 text-success-800 border-success-500/30'
  if (c.severity === 'blocker') return 'bg-danger-50 text-danger-700 border-danger-500/40'
  return 'bg-warning-50 text-warning-700 border-warning-500/40'
}
function checkStatusLabel(c: { ok: boolean; severity: string; na?: boolean }): string {
  if (c.na) return t('taxReturn.check_na')
  if (c.ok) return t('taxReturn.check_ok')
  if (c.severity === 'blocker') return t('taxReturn.check_blocker')
  return t('taxReturn.check_warning')
}

// P-1 — nepodporované/neúplné situace (typ poplatníka, likvidace, ATAD/CFC, atypické
// zdaňovací období…). Backend je vrací jako kontroly s klíčem `unsupported_*`, ale
// v generickém checklistu by z nich byl jen holý titulek; hláška i doporučený krok
// chodí ze serveru, takže se vypisují ve vlastním bloku a z checklistu se vyřadí.
const UNSUPPORTED_PREFIX = 'unsupported_'
const regularChecks = computed(() =>
  (prefinalize.value?.checks ?? []).filter((c) => !c.key.startsWith(UNSUPPORTED_PREFIX)))
const unsupportedCases = computed(() =>
  (prefinalize.value?.checks ?? []).filter((c) => c.key.startsWith(UNSUPPORTED_PREFIX)
    // Totéž už říká blokující kontrola vyhlášky, varování by tvrdilo, že finalizace projde.
    && !(c.key === 'unsupported_accounting_decree_unsupported' && prefinalize.value?.checks.some(b => b.key === 'accounting_decree_xml'))))
// Souhrn v hlavičce checklistu musí počítat jen to, co je pod ním vidět. Serverové
// `summary` zahrnuje i nálezy `unsupported_*`, které mají vlastní blok nad seznamem —
// bez přepočtu hlásila hlavička „3 blokující" nad seznamem s jediným řádkem.
const regularSummary = computed(() => ({
  // Stejná pravidla jako v PreFinalizeCheckService::run(): rozhoduje `ok`, ne závažnost.
  // Nerelevantní kontroly (`na`) se do souhrnu nepočítají vůbec.
  ok: regularChecks.value.filter((c) => c.ok).length,
  warning: regularChecks.value.filter((c) => !c.ok && !c.na && c.severity !== 'blocker').length,
  blocker: regularChecks.value.filter((c) => !c.ok && !c.na && c.severity === 'blocker').length,
}))
function depreciationDuplicates(c: PreFinalizeCheck): { inventory_number: string; amount: number }[] {
  const list = c.value?.duplicates
  return Array.isArray(list) ? (list as { inventory_number: string; amount: number }[]) : []
}
function caseText(c: PreFinalizeCheck, field: 'message' | 'action'): string {
  return String(c.value?.[field] ?? '')
}

/** Hranice účetního období přiznání pro prokliky do deníku. */
function periodBound(key: 'starts_on' | 'ends_on'): string {
  const period = state.value?.podklady?.period as Record<string, unknown> | null | undefined
  return typeof period?.[key] === 'string' ? (period[key] as string) : ''
}

/** Převezme dary z obratu účtu 543 do souhrnné částky darů (položky darů mají přednost). */
function applyDonations543(amount: number) {
  if (isFinal.value || (inputs.donation_items || []).length) return
  inputs.donations = Math.round(amount * 100) / 100
  dirty.value = true
  switchTab('upravy')
}

/** Typ přiznání (položka 04) zjištěný serverem, platí při volbě Automaticky. */
const resolvedReturnType = computed(() => (state.value?.podklady?.return_type as { code?: string } | undefined)?.code ?? 'A')
const RETURN_TYPE_CASES = ['unsupported_return_type_undecided', 'unsupported_tax_period_short_calendar', 'unsupported_tax_period_atypical']
const canChooseReturnType = computed(() => auth.canWrite('reports') && !isFinal.value)
async function chooseReturnType(code: string) {
  if (!canChooseReturnType.value || saving.value) return
  inputs.return_type = code
  dirty.value = true
  await save()
}
const foundationBusy = ref(false)
/** Den vzniku firmy z ARES: server podle něj typ přiznání určí sám. */
async function verifyFoundation() {
  const ic = supplierStore.currentSupplier?.ic
  if (!ic || foundationBusy.value) return
  foundationBusy.value = true
  try {
    await clientsApi.lookupAres(ic)
    await reloadAfterAction()
    if ((state.value?.podklady?.return_type as { needs_choice?: boolean } | undefined)?.needs_choice) toast.warning(t('taxReturn.return_type_ares_unknown'))
  } catch (e) {
    toast.error(apiErrorMessage(e, t('taxReturn.return_type_ares_unknown')))
  } finally {
    foundationBusy.value = false
  }
}

function applyLossSuggestion() {
  if (isFinal.value) return
  inputs.loss_carryforward = taxLosses.value.suggested || 0
  dirty.value = true
}

function blankInputs(): Record<string, any> {
  const common = { last_known_tax: null, last_known_loss: null, d_zjist: '', amend_reason: '' }
  if (type.value === 'po') {
    return {
      manual_increase_items: [], manual_decrease_items: [], donation_items: [],
      loss_carryforward: 0, donations: 0,
      // § 34 odst. 3 — výjimka o.p.s. z vyloučení odečtu ztráty (null = žádná).
      loss_exception_34_3: null,
      // Položka 04 (null = podle dne vzniku firmy).
      return_type: null,
      // § 34/4 — odečty na VaV (ř. 242) a odborné vzdělávání (ř. 243).
      rnd_deduction: 0, education_deduction: 0, rnd_periods: [], education_periods: [], rnd_group: [],
      disabled_employees_avg: 0, disabled_employees_severe_avg: 0,
      // § 35/4 — sleva za zastavenou exekuci (ř. 3 tabulky H přílohy č. 1 II. oddílu).
      stopped_execution_credit: 0,
      // Zahraniční příjmy (ř. 210, 320) a samostatný základ daně (ř. 331 až 335).
      foreign_exempt_items: [], foreign_tax_full: 0, foreign_tax_states: [], separate_base_items: [],
      partner_education: null, partner_rnd: null, partner_credits: null,
      // Komanditní společnost: podíl komplementářů na zisku v % (ř. 201), null = zákonná polovina.
      general_partner_share_pct: null,
      tax_paid_advances: 0, filing_deadline: '', notes: '',
      // Volba účtu pro vrácení přeplatku (null = automaticky, viz bankAccountOptions)
      // a žádost o předání Přílohy do sbírky listin (výchozí ANO, lze vypnout).
      bank_account_id: null, puz_to_registry: true,
      ...common,
    }
  }
  return {
    s6_employment: { income: 0, withholding: 0 },
    s8_capital: { base: 0 },
    s9_rental: { income: 0, expenses: 0, expense_mode: 'actual' },
    // § 10 se zadává výhradně položkově (druh příjmu + částky). Dřívější jednořádkový
    // souhrn `s10_other` už formulář nemá — server ho při načtení i uložení převede na
    // jednu položku, protože do podání se souhrn bez položek nikdy nedostal.
    s10_items: [],
    // § 16a — samostatný základ daně (zahraniční podíly na zisku, sazba 15 %).
    s16a_separate_base: 0,
    // Mzdy (Příloha č. 1, kc_dpfmz18) — null = převzít ze mzdové agendy.
    s7_payroll_gross: null,
    social_paid_advances: 0, health_paid_advances: 0,
    loss_carryforward: 0,
    tax_paid_advances: 0, notes: '',
    ...common,
  }
}

// Poslední známá daň a ztráta, které do prázdného pole předvyplnila aplikace. Dokud do pole uživatel nezasáhne,
// neukládají se (null = odvodit): uložená částka platí za ruční a po novém podání by zůstala stará.
// Zásah značku zruší, takže jde uložit i částka shodná s návrhem.
const prefilledKnown = ref<Record<string, number>>({})
function withoutPrefilled(form: Record<string, any>, prefilled: Record<string, number>): Record<string, any> {
  const payload: Record<string, any> = { ...form }
  for (const [key, value] of Object.entries(prefilled)) {
    if (payload[key] === value) payload[key] = null
  }
  return payload
}
function inputsToSave(): Record<string, any> {
  return withoutPrefilled(inputs, prefilledKnown.value)
}
/** Částky, proti kterým se počítá rozdíl. Prázdné pole je nula: finální přiznání bez známého základu nulu ukazuje, rozpracované ne. */
function shownKnown(): string {
  return JSON.stringify([inputs.last_known_tax, inputs.last_known_loss].map(v => Number(v) || 0))
}

/** Ohlásí změnu částky proti té, kterou stránka ukazovala. Trvalé upozornění je pod kontrolou, od tlačítek nemusí být vidět. */
function noteKnownChange(before: string) {
  knownChanged.value = variant.value === 'dodatecne' && shownKnown() !== before
  if (knownChanged.value) toast.warning(t('taxReturn.last_known_changed'))
}

/** Obsah formuláře podle načteného přiznání. */
function formFromServer(loaded: Record<string, unknown>, suggestedTax: number | null) {
  const base = blankInputs()
  const merged: Record<string, any> = { ...base }
  for (const k of Object.keys(base)) {
    if (loaded[k] !== undefined && loaded[k] !== null) merged[k] = loaded[k]
  }
  // Značka předvyplnění záloh z párování: server ji při uložení ponechá jen u neupravené částky,
  // aby další spárovaná záloha předvyplnění zvýšila.
  for (const k of Object.keys(loaded)) {
    if (k.endsWith('_paid_advances_auto') && typeof loaded[k] === 'number') merged[k] = loaded[k]
  }
  const prefilled: Record<string, number> = {}
  if (variant.value === 'dodatecne' && merged.last_known_tax == null && suggestedTax != null) {
    merged.last_known_tax = prefilled.last_known_tax = suggestedTax
  }
  const suggestedLoss = state.value?.last_known_loss_suggested
  if (variant.value === 'dodatecne' && merged.last_known_loss == null && suggestedLoss != null) {
    merged.last_known_loss = prefilled.last_known_loss = suggestedLoss
  }
  if (state.value?.podklady.accounting_decree === '504') { merged.nonprofit = JSON.parse(JSON.stringify(loaded.nonprofit ?? {})); merged.puz_to_registry = false }
  return { form: merged, prefilled }
}

function hydrateInputs(loaded: Record<string, unknown>, suggestedTax: number | null = null) {
  const { form, prefilled } = formFromServer(loaded, suggestedTax)
  for (const k of Object.keys(inputs)) delete inputs[k]
  unreadableItems.clear()
  unreadableFields.clear()
  clearInputsRejected()
  prefilledKnown.value = prefilled
  Object.assign(inputs, form)
  dirty.value = false
  loadedInputs = JSON.stringify(inputsToSave())
}

const sameValue = (a: unknown, b: unknown) => JSON.stringify(a) === JSON.stringify(b)
/** Porovnávací obsah pro {@link hasUnsavedEdits}: hodnoty ze serveru v pořadí klíčů formuláře. */
function loadedLike(form: Record<string, any>, server: Record<string, any>): string {
  return JSON.stringify(Object.fromEntries(Object.keys(form).map(key => [key, server[key]])))
}
/**
 * Převezme nově načtené vstupy a rozepsané nechá být. Vrací true, když server mezitím změnil i pole, které uživatel
 * upravil. Předvyplnění zaplacených záloh se za takovou změnu nepočítá.
 */
function mergeInputs(loaded: Record<string, unknown>, suggestedTax: number | null): boolean {
  const { form, prefilled } = formFromServer(loaded, suggestedTax)
  const server = withoutPrefilled(form, prefilled)
  const before = JSON.parse(loadedInputs) as Record<string, any>
  const mine = inputsToSave()
  let conflict = false
  for (const key of new Set([...Object.keys(form), ...Object.keys(mine)])) {
    const advance = key.includes('_paid_advances')
    // Předvyplnění a jeho zrušení ruční údaj nepřebíjí, cizí ruční zápis záloh ale střet je.
    const prefill = key.endsWith('_auto') || (advance && (!form[key] || form[key + '_auto'] === form[key]))
    // U nečitelného data a položky se neví, do kterého pole patří, chrání se proto všechna kromě záloh.
    const edited = !sameValue(mine[key], before[key]) || unreadableFields.has(key)
      || (!advance && unreadableCount() > 0)
    if (edited) {
      if (!prefill && !sameValue(server[key], before[key]) && !sameValue(server[key], mine[key])) {
        conflict = true
        // Původní hodnota zůstane k porovnání, jinak by další obnova střet už nepoznala.
        server[key] = before[key]
      }
      continue
    }
    if (!sameValue(inputs[key], form[key])) {
      if (key in form) inputs[key] = form[key]
      else delete inputs[key]
    }
    if (key in prefilled) prefilledKnown.value[key] = prefilled[key]!
    else delete prefilledKnown.value[key]
  }
  loadedInputs = loadedLike(inputsToSave(), server)
  return conflict
}

// Rodná čísla rodiny (H28): profil je nese jen maskovaná. Plná hodnota se načte až
// na výslovné „Zobrazit" (auditované odhalení) a platí jen pro načtené řádky profilu;
// uložením dostanou řádky nová id, proto se odhalení při každém načtení zahodí.
const familyReveal = ref<TaxFamilyReveal | null>(null)
const familyRevealShown = ref(false)
const familyRevealing = ref(false)
const canEditFamily = computed(() => auth.canWrite('reports') && !isFinal.value)
const hasStoredFamilyBirthNumbers = computed(() =>
  (profile.children ?? []).some(c => c.has_birth_number) || !!profile.spouse_claim?.has_birth_number)

function familyPlaceholder(person: TaxFamilyIdentity): string {
  if (person.has_birth_number && !person.birth_number_clear) {
    return person.birth_number_masked ?? t('taxReturn.birth_number')
  }
  return t('taxReturn.birth_number')
}
function familyRevealed(kind: 'child' | 'spouse', person: TaxFamilyIdentity): string | null {
  if (!familyRevealShown.value || !familyReveal.value || !person.id) return null
  const hit = kind === 'spouse'
    ? (familyReveal.value.spouse?.id === person.id ? familyReveal.value.spouse : null)
    : familyReveal.value.children.find(c => c.id === person.id)
  return hit?.birth_number ?? null
}
async function toggleFamilyReveal() {
  if (familyRevealShown.value) {
    familyRevealShown.value = false
    familyReveal.value = null
    return
  }
  if (familyRevealing.value) return
  familyRevealing.value = true
  error.value = ''
  try {
    familyReveal.value = await taxApi.revealFamily(year.value)
    familyRevealShown.value = true
  } catch (e) {
    showError(e, t('taxReturn.birth_number_reveal_failed'))
  } finally {
    familyRevealing.value = false
  }
}
function toggleFamilyClear(person: TaxFamilyIdentity) {
  person.birth_number_clear = !person.birth_number_clear
  if (person.birth_number_clear) person.birth_number = ''
}

function profileFromServer(loaded: Record<string, any>): Partial<TaxProfile> {
  const form: Partial<TaxProfile> = { ...loaded }
  if (!Array.isArray(form.activities)) form.activities = []
  if (!Array.isArray(form.children)) form.children = []
  if (!Array.isArray(form.osvc_months) || form.osvc_months.length === 0) {
    form.osvc_months = Array.from({ length: 12 }, (_, i): OsvcMonth => ({
      month: i + 1, activity_status: 'main', social_participates: true,
      health_minimum_applies: true, state_insured: false, employed: false, new_osvc: false,
    }))
  }
  return form
}
function hydrateProfile(loaded: Record<string, any>) {
  familyReveal.value = null
  familyRevealShown.value = false
  for (const key of Object.keys(profile)) delete (profile as any)[key]
  Object.assign(profile, profileFromServer(loaded))
  profileDirty.value = false
  clearRejected()
  loadedProfile = JSON.stringify(profile)
}
/** Totéž co {@link mergeInputs} pro daňový profil. Ten verzi záznamu nemá. */
function mergeProfile(loaded: Record<string, any>) {
  const server = profileFromServer(loaded) as Record<string, any>
  const before = JSON.parse(loadedProfile) as Record<string, any>
  const mine = profile as Record<string, any>
  for (const key of new Set([...Object.keys(server), ...Object.keys(mine)])) {
    if (!sameValue(mine[key], before[key]) || (key === 'children' && unreadableDates.size) || sameValue(mine[key], server[key])) continue
    if (key in server) mine[key] = server[key]
    else delete mine[key]
  }
  loadedProfile = loadedLike(mine, server)
}

// Uzávěrka daňové evidence se nenačetla: bez hlášky by panel jen zmizel a s ním i cesta k jejímu dokončení.
const closingError = ref('')
async function loadClosing(keepEdits = false) {
  if (keepEdits && hasUnsavedClosing()) return
  closingError.value = ''
  if (type.value !== 'fo' || state.value?.podklady.accounting_mode !== 'tax_evidence'
    || !auth.canRead('tax_evidence')) { setClosing(null); return }
  const request = loadRequest
  let loaded: TaxEvidenceClosing | null = null
  let failure = ''
  try { loaded = await taxEvidenceApi.closing(year.value) } catch (e) { failure = apiErrorMessage(e) || t('common.error') }
  // Během čekání mohl uživatel uzávěrku začít upravovat nebo přepnout rok.
  if (request !== loadRequest || (keepEdits && hasUnsavedClosing())) return
  closingError.value = failure
  // Obnova po jiné akci nechá naposledy načtenou uzávěrku na obrazovce.
  if (!failure || !keepEdits) setClosing(loaded)
}
async function retryClosing() {
  const discard = hasUnsavedClosing()
  if (discard && !await confirmDiscardChanges()) return
  closingBusy.value = true
  try { await loadClosing(!discard) } finally { closingBusy.value = false }
}

// Nevypořádaný výsledek (931) se zapisuje v uzávěrce období; chyba přiznání nese jen rok.
const decisionPeriodId = computed(() => errorCode.value === PENDING_RESULT_CODE && auth.canWrite('accounting.periods.close') ? periods.value.find(p => p.fiscal_year === year.value)?.id ?? null : null)

let loadRequest = 0
async function load() {
  const request = ++loadRequest
  loading.value = true
  error.value = ''
  errorCode.value = ''
  exportWarning.value = ''
  knownChanged.value = false
  // Načtení formulář odpojí a nečitelné datum by z rozhodnutí zmizelo, konec by se pak uložil jako otevřený.
  if (unreadableOverrideDates.size) {
    editingOverrideId.value = null
    toast.warning(t('taxReturn.override_closed'))
  }
  try {
    const s = await taxReturnApi.get(type.value, year.value, variant.value, seqParam())
    if (request !== loadRequest || openRequestedReturn(s)) return
    state.value = s
    // Sync skutečně načteného pořadí dodatečného (bez retriggeru — ref není watchovaný).
    if (variant.value === 'dodatecne') dodatecneSeq.value = s.return.variant_seq
    hydrateInputs(s.return.inputs, s.last_known_tax_suggested)
    hydrateProfile((s.podklady.profile as Record<string, any>) ?? {})
    await loadClosing()
  } catch (e) {
    if (request !== loadRequest) return
    showError(e)
    state.value = null
  } finally {
    if (request === loadRequest) loading.value = false
  }
}

/**
 * Obnoví přiznání po akci, která ho na serveru změnila (uzávěrka, zálohy, evidence ztrát). Úplné načtení by odpojilo
 * formulář a zahodilo rozepsané změny i nečitelný text, proto se při nich převezme jen to, co uživatel neupravil.
 * `quiet` formulář nikdy neodpojí a dosavadní hlášku nesmaže. Patří k akcím, které samy nic nepředvyplnily: verzi přiznání mohly na serveru
 * změnit taky, předpisy záloh se totiž párují s platbami při každém čtení.
 */
async function reloadAfterAction(quiet = false): Promise<void> {
  if (!quiet && !hasUnsavedEdits() && !hasUnsavedClosing() && !unreadableOverrideDates.size && !payingId.value) return load()
  // Právě běžící uložení se počítá taky, jeho hláška musí zůstat.
  const startRuns = savingRuns - (saving.value ? 1 : 0)
  try {
    for (;;) {
      if (saving.value) await new Promise<void>((resolve) => { watch(saving, () => resolve(), { once: true }) })
      // Přiznání se právě načítá (např. jiný rok), rozepsané změny patří k předchozímu.
      if (loading.value || !state.value) return load()
      const draft = state.value
      const request = loadRequest
      const runs = savingRuns
      const fresh = await taxReturnApi.get(type.value, year.value, variant.value, seqParam())
      if (request !== loadRequest) return
      // Mezitím proběhlo nebo běží uložení, načtený stav už nemusí platit.
      if (runs !== savingRuns || state.value !== draft) continue
      if (fresh.return.status !== draft.return.status) return load()
      const version = draft.return.row_version
      const known = shownKnown()
      state.value = fresh
      // Se starou verzí server uložení odmítne, takže cizí změnu stejného pole nepřepíše.
      if (mergeInputs(fresh.return.inputs, fresh.last_known_tax_suggested)) state.value.return.row_version = version
      mergeProfile((fresh.podklady.profile as Record<string, any>) ?? {})
      if (shownKnown() !== known) noteKnownChange(known)
      if (!quiet) {
        exportWarning.value = ''
        // Chybu předchozí akce zruší jako úplné načtení. Hláška o neuložených polích i o uložení během obnovy platí dál.
        if (startRuns === savingRuns && !unreadableCount() && !hasInvalidAmounts() && !hasInvalidItems()) error.value = errorCode.value = ''
      }
      await loadClosing(true)
      return
    }
  } catch (e) {
    showError(e)
  }
}

// Existující dodatečná přiznání za období (pro sub-výběr č. N + časovou osu).
const dodatecneList = computed(() =>
  (state.value?.available_variants ?? []).filter(v => v.variant === 'dodatecne')
    .sort((a, b) => a.variant_seq - b.variant_seq))
const inheritedFrom = computed(() => {
  const source = state.value?.return.inputs.inherited_from
  if (!source) return ''
  return source.variant === 'dodatecne' ? t('taxReturn.inherited_dodatecne', { n: source.variant_seq }) : t(`taxReturn.inherited_${source.variant}`)
})
const maxDodatecneSeq = computed(() => dodatecneList.value.reduce((m, v) => Math.max(m, v.variant_seq), 0))

const openDodatecne = computed(() => dodatecneList.value.find(v => v.status !== 'final')?.variant_seq ?? 0)

/** Jiný druh, pořadí nebo rok načte formulář znovu, rozepsané údaje by bez dotazu zmizely. */
async function canLeaveForm(): Promise<boolean> {
  return !hasUnsavedForm() || await confirmDiscardChanges()
}
function hasUnsavedForm(): boolean {
  return !!state.value && !loading.value && (hasUnsavedEdits() || hasUnsavedClosing())
}
useUnsavedGuard(hasUnsavedForm)
async function selectVariant(v: TaxReturnVariant) {
  if (v === variant.value || !await canLeaveForm()) return
  requestedReturn = null
  if (v === 'dodatecne') dodatecneSeq.value = 0 // auto → poslední existující / č. 1
  variant.value = v
}
async function selectYear(event: Event) {
  const select = event.target as HTMLSelectElement
  const requested = Number(select.value)
  select.value = String(year.value)
  if (await canLeaveForm()) year.value = requested
}
async function selectDodatecne(seq: number) {
  if (seq === state.value?.return.variant_seq || !await canLeaveForm()) return
  dodatecneSeq.value = seq
  await load()
}
async function newDodatecne() {
  if (!await canLeaveForm()) return
  dodatecneSeq.value = maxDodatecneSeq.value + 1
  await load()
}
const canDeleteDraft = computed(() => !!state.value && !isFinal.value && variant.value !== 'radne'
  && !state.value.return.last_submission_id && (variant.value === 'opravne' || state.value.return.variant_seq === maxDodatecneSeq.value))
async function deleteDraft() {
  if (!state.value || !await confirm({ title: t('taxReturn.delete_draft'), message: t('taxReturn.delete_draft_confirm'), confirmLabel: t('taxReturn.delete_draft'), variant: 'danger' })) return
  const { variant: kind, variant_seq: seq, row_version: version } = state.value.return
  saving.value = true
  error.value = ''
  errorCode.value = ''
  try {
    await taxReturnApi.deleteDraft(type.value, year.value, version, kind, seq)
    if (kind === 'dodatecne' && seq > 1) {
      dodatecneSeq.value = seq - 1
      await load()
    } else {
      variant.value = 'radne'
    }
    toast.success(t('taxReturn.delete_draft_done'))
  } catch (e) {
    showError(e)
    if (needsReload(e)) await load()
  } finally {
    saving.value = false
  }
}

async function save(): Promise<boolean> {
  if (!state.value || isFinal.value || saving.value || loading.value || filedImportApplying.value) return false
  const draft = state.value
  const request = loadRequest
  saving.value = true
  error.value = ''
  errorCode.value = ''
  const invalidFields = await hasUnreadableDates(unreadableDates) || hasInvalidAmounts()
  if (invalidFields || hasInvalidItems()) {
    error.value = t(invalidFields ? 'taxReturn.amount_error.not_saved' : 'taxReturn.item_error.not_saved')
    switchTab('upravy')
    saving.value = false
    return false
  }
  try {
    if (type.value === 'fo' && profileDirty.value) {
      const savedYear = year.value
      clearRejected()
      const savedProfile = await taxApi.saveProfile({ ...(profile as TaxProfile), year: savedYear }).catch((e) => {
        if (request === loadRequest && rejectFields(e)) switchTab('upravy')
        throw e
      })
      if (request !== loadRequest || draft !== state.value) return false
      hydrateProfile(savedProfile as unknown as Record<string, any>)
      toast.success(t('tax.saved_for_year', { year: fiscalPeriodLabel(savedYear) }))
    }
    const known = shownKnown()
    clearInputsRejected()
    const s = await taxReturnApi.saveInputs(type.value, year.value, inputsToSave(), state.value.return.row_version, variant.value, seqParam()).catch((e) => {
      if (request === loadRequest && rejectInputs(e)) switchTab('upravy')
      throw e
    })
    if (request !== loadRequest || draft !== state.value) return false
    state.value = s
    hydrateInputs(s.return.inputs, s.last_known_tax_suggested)
    resetFilingPreview()
    // Základ rozdílu mohlo mezitím změnit zaznamenané podání, uživatel ho musí vidět dřív, než přiznání uzamkne.
    noteKnownChange(known)
    return true
  } catch (e: any) {
    if (request !== loadRequest) return false
    if (needsReload(e)) await load()
    if (state.value) showError(e)
    return false
  } finally {
    saving.value = false
  }
}

// Odstranění neplatného vstupu: jen potvrzená akce uživatele, uloží se spolu s rozepsanými změnami stránky.
async function removeInvalidInput(removal: Record<string, unknown>) {
  if (!state.value || isFinal.value || saving.value) return
  const before = state.value
  // Původní objekty, ne kopie: na položku se váže i označení nečitelné částky.
  const kept = Object.fromEntries(Object.keys(removal).map(key => [key, inputs[key]]))
  for (const [key, value] of Object.entries(removal)) {
    inputs[key] = key === 'nonprofit' ? { ...(inputs.nonprofit ?? {}), ...(value as Record<string, unknown>) } : value
  }
  await save()
  // Neuložené odstranění by jinak tiše čekalo na další uložení stránky.
  if (error.value && state.value === before) Object.assign(inputs, kept)
}

async function finalize() {
  if (!state.value || saving.value || loading.value || filedImportApplying.value) return
  // Hláška předchozího pokusu (např. `tax_return_busy`) nesmí zablokovat opakování.
  error.value = ''
  errorCode.value = ''
  // Uzávěrka se ukládá zvlášť. Přiznání by se uzamklo bez jejích rozepsaných částek.
  if (hasUnsavedClosing()) {
    error.value = t('taxReturn.closing_unsaved')
    switchTab('upravy')
    return
  }
  // Dodatečné se ukládá vždy: uložení načte aktuální základ rozdílu a odmítne souběžnou změnu konceptu.
  if ((variant.value === 'dodatecne' || dirty.value || hasUnsavedEdits() || hasInvalidItems() || hasInvalidAmounts()) && !await save()) return
  if (!state.value || isFinal.value || loading.value) return
  // Uložení ohlásilo změnu základu rozdílu.
  if (knownChanged.value) return
  saving.value = true
  try {
    state.value = await taxReturnApi.finalize(type.value, year.value, state.value!.return.row_version, variant.value, seqParam(), state.value!.nonprofit_filing_proof_hash)
    hydrateInputs(state.value.return.inputs, state.value.last_known_tax_suggested)
    resetFilingPreview()
  } catch (e: any) {
    if (needsReload(e)) await load()
    if (state.value) showError(e)
  } finally {
    saving.value = false
  }
}

async function reopen() {
  if (!state.value) return
  saving.value = true
  error.value = ''
  errorCode.value = ''
  try {
    const known = shownKnown()
    state.value = await taxReturnApi.reopen(type.value, year.value, state.value.return.row_version, variant.value, seqParam())
    hydrateInputs(state.value.return.inputs, state.value.last_known_tax_suggested)
    noteKnownChange(known)
  } catch (e: any) {
    showError(e)
    if (needsReload(e)) await load()
  } finally {
    saving.value = false
  }
}

const pdfInput = ref<HTMLInputElement | null>(null)
const statementPdf = computed(() => state.value?.return.inputs.statement_pdf as
  { bytes: number; pages: number; sha256: string } | undefined)

async function changePdf(file: File | null) {
  const draft = state.value
  if (!draft || isFinal.value || saving.value || loading.value || draft.return.type !== 'po') return
  const { year: period, variant: kind, variant_seq: seq, row_version: version } = draft.return
  if (file && (file.size > 10485760 || !/\.pdf$/i.test(file.name))) {
    toast.error(t('taxReturn.pdf_limit'))
    return
  }
  if (!window.confirm(file ? t('taxReturn.pdf_confirm', { file: file.name, year: period }) : t('taxReturn.pdf_remove_confirm'))) return
  saving.value = true
  try {
    const changed = await taxReturnApi.changeStatementPdf(period, kind, seq, version, file)
    if (state.value !== draft) return
    state.value = changed
    toast.success(t(file ? 'taxReturn.pdf_uploaded' : 'taxReturn.pdf_removed'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    saving.value = false
  }
}

function choosePdf() {
  const picker = pdfInput.value
  const file = picker?.files?.[0]
  if (!picker || !file) return
  picker.value = ''
  void changePdf(file)
}

async function downloadPdfAttachment() {
  const row = state.value?.return
  if (!row) return
  try {
    await downloadApiFile(taxReturnApi.statementPdfUrl(row.year, row.variant, row.variant_seq), `priloha-ucetni-zaverky-${row.year}.pdf`)
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

async function downloadXml() {
  const url = isFinal.value
    ? taxReturnApi.xmlUrl(type.value, year.value, variant.value, seqParam())
    : taxReturnApi.previewXmlUrl(year.value, variant.value, seqParam(), type.value)
  try {
    const headers = await downloadApiFile(url)
    exportWarning.value = headers['x-validation-status'] === 'failed'
      ? t('taxReturn.xml_validation_warning')
      : Number(headers['x-business-errors'] ?? 0) > 0 ? t('taxReturn.xml_business_warning') : ''
    if (isFinal.value && !exportWarning.value && warnings.value.length === 0 && !prefinalize.value?.checks.some(c => !c.ok && !c.na)) {
      await router.push('/reports/submissions')
    }
  } catch (e) {
    showError(e)
  }
}

async function downloadReportPdf() {
  try {
    await downloadApiFile(taxReturnApi.reportPdfUrl(type.value, year.value, variant.value, seqParam()), `${type.value}-${year.value}-sestava.pdf`)
  } catch (e) {
    showError(e)
  }
}

function addActivity() {
  // § 7 odst. 7 ZDP: výdaje u všech činností stejně — nová činnost přebírá způsob těch stávajících.
  const mode = profile.activities![0]?.expense_mode ?? (profile.use_actual_expenses ? 'actual' : 'pausal')
  profile.activities!.push({ name: '', nace_code: '', expense_mode: mode, expense_rate: 60,
    income: 0, expenses: 0, active_months: 12 } as TaxActivity)
}
function addChild() {
  profile.children!.push({ first_name: '', last_name: '', birth_number: '', birth_date: null,
    shared_household_proved: false, other_parent_not_claimed_proved: false, preschool_expenses: 0,
    months: Array.from({ length: 12 }, (_, i) => ({ month: i + 1, order: 1, ztpp: false, claimed: true })) } as TaxChild)
}
function enableSpouse() {
  profile.spouse_claim = { first_name: '', last_name: '', birth_number: '', birth_date: null,
    eligible_months: 12, ztpp: false, own_income: 0, income_proved: false,
    shared_household_proved: false, child_under_three_proved: false } as SpouseClaim
}
function addS10Item() {
  if (!Array.isArray(inputs.s10_items)) inputs.s10_items = []
  inputs.s10_items.push({ kind_code: '', code: '', text: '', income: 0, expenses: 0 })
}
function addClosingAdjustment() {
  closing.value?.adjustments.push({ adjustment_on: `${year.value}-12-31`, kind: 'section23_other',
    direction: 'neutral', amount: 0, description: '' } as TaxEvidenceAdjustment)
}
/** Číselné pole uzávěrky: klíč úpravy drží řádek, zůstatek cestu. Nečitelný text odebraného řádku nevadí. */
function closingKey(path: string, row: object | null = null): string {
  return row ? `row:${itemKey(row)}` : path
}
function closingField(path: string, row: object | null = null) {
  const key = closingKey(path, row)
  return {
    error: unreadableClosingFields.has(key) ? t('taxReturn.profile_not_number') : closingRejected(path),
    onUnreadable: (unreadable: boolean) => { unreadableClosingFields[unreadable ? 'add' : 'delete'](key) },
  }
}
function unreadableClosingAmounts(): boolean {
  const rows = new Set((closing.value?.adjustments ?? []).map(row => closingKey('', row)))
  return [...unreadableClosingFields].some(key => !key.startsWith('row:') || rows.has(key))
}
async function closingReadable(): Promise<boolean> {
  error.value = ''
  errorCode.value = ''
  if (await hasUnreadableDates(unreadableClosingDates) || unreadableClosingAmounts()) error.value = t('taxReturn.closing_not_saved')
  return error.value === ''
}
async function storeClosing(year: number, edited: TaxEvidenceClosing): Promise<TaxEvidenceClosing> {
  clearClosingRejected()
  return taxEvidenceApi.saveClosing(year, edited, edited.row_version).catch((e) => {
    if (closing.value === edited) rejectClosing(e)
    throw e
  })
}
async function saveClosing() {
  if (!closing.value || !await closingReadable()) return
  closingBusy.value = true
  try { setClosing(await storeClosing(year.value, closing.value)); await reloadAfterAction() }
  catch (e) { showError(e) } finally { closingBusy.value = false }
}
async function finalizeClosing() {
  if (!closing.value || !await closingReadable()) return
  const request = loadRequest
  const closedYear = year.value
  let saved = false
  closingBusy.value = true
  try {
    // Dokončení uzamkne stav uložený na serveru, rozepsané úpravy se proto nejdřív uloží.
    if (hasUnsavedClosing()) {
      const stored = await storeClosing(closedYear, closing.value)
      if (request !== loadRequest) return
      setClosing(stored)
      saved = true
    }
    const final = await taxEvidenceApi.finalizeClosing(closedYear, closing.value.row_version)
    if (request !== loadRequest) return
    setClosing(final)
    await reloadAfterAction()
  } catch (e) {
    if (saved) await reloadAfterAction()
    showError(e)
  } finally { closingBusy.value = false }
}
async function reopenClosing() {
  if (!closing.value) return
  closingBusy.value = true
  try { setClosing(await taxEvidenceApi.reopenClosing(year.value, closing.value.row_version)); await reloadAfterAction() }
  catch (e) { showError(e) } finally { closingBusy.value = false }
}

// ── Pojistné (FO) ──────────────────────────────────────────────────────────
const insurance = ref<InsuranceSummary | null>(null)
const insuranceLoading = ref(false)
async function loadInsurance() {
  if (type.value !== 'fo') return
  insuranceLoading.value = true
  try {
    insurance.value = await taxReturnApi.insurance(year.value)
  } catch { insurance.value = null } finally { insuranceLoading.value = false }
}
function downloadInsurancePdf() {
  window.open(taxReturnApi.insurancePdfUrl(year.value), '_blank')
}
function downloadCsszXml() {
  window.open(taxReturnApi.csszXmlUrl(year.value), '_blank')
}
function downloadHealthPdf() {
  window.open(taxReturnApi.healthPdfUrl(year.value), '_blank')
}

// ── Zálohy na daň a pojistné (E9) ──────────────────────────────────────────
const advances = ref<AdvanceSchedule[]>([])
const advancesLoading = ref(false)
const advancesBusy = ref(false)
const advancesMsg = ref('')
// Hlášku nemaže: volají ji i akce, které právě ohlásily výsledek. Maže ji každá nová akce sama.
// Selhání načtení se k hlášce připojí, jinak by vedle úspěchu stálo jen „žádné předpisy“.
async function loadAdvances() {
  const current = sameAdvancesScope()
  advancesLoading.value = true
  try {
    const res = await taxReturnApi.advances(type.value, year.value)
    if (!current()) return
    advances.value = res.schedules
    await loadOverridesOverview()
  } catch (e) {
    if (!current()) return
    advances.value = []
    advancesMsg.value = [advancesMsg.value, apiErrorMessage(e)].filter(Boolean).join(' ')
  } finally { advancesLoading.value = false }
}
/** Výsledek akce patří roku a typu, pro který začala; po přepnutí se už neukazuje. */
function sameAdvancesScope(): () => boolean {
  const [startedType, startedYear] = [type.value, year.value]
  return () => type.value === startedType && year.value === startedYear
}
/** Společný průběh akcí se zálohami: smaže starou hlášku a chybu ukáže jen u roku, pro který akce začala. */
async function runAdvancesAction(work: (current: () => boolean) => Promise<void>) {
  const current = sameAdvancesScope()
  advancesBusy.value = true
  advancesMsg.value = ''
  try {
    await work(current)
  } catch (e) { if (current()) advancesMsg.value = apiErrorMessage(e) } finally { advancesBusy.value = false }
}
async function reloadAdvances() {
  advancesMsg.value = ''
  await loadAdvances()
  await reloadAfterAction(true)
}
/** Účetní období před a po zvoleném. Fyzická osoba podává za kalendářní rok. */
const nextPeriod = (key: number) => adjacentFiscalPeriod(type.value === 'po' ? periods.value : [], key, 1)
const previousPeriod = (key: number) => adjacentFiscalPeriod(type.value === 'po' ? periods.value : [], key, -1)
async function generateAdvances() {
  const scope = rebuildScope()
  await runAdvancesAction(async current => {
    // Předpisy vzniknou na následující rok, v tabulce zvoleného roku tedy vidět nejsou.
    const target = nextPeriod(year.value)
    const counts = await taxReturnApi.generateAdvances(type.value, year.value)
    recordRebuild(scope, [target])
    if (current()) advancesMsg.value = generatedMessage(counts, target)
    await loadAdvances()
  })
}
function generatedMessage(counts: AdvanceGeneratedCounts, forYear: number): string {
  // Server vrací počet podle výpočtu, i když jsou některé splatnosti už zaplacené a zůstaly beze změny.
  const n = counts.tax + counts.social + counts.health
  return n ? t('taxReturn.advances_generated', { year: fiscalPeriodLabel(forYear), n }) : t('taxReturn.advances_generated_none', { year: fiscalPeriodLabel(forYear) })
}
async function matchAdvances() {
  await runAdvancesAction(async current => {
    const res = await taxReturnApi.matchAdvances(type.value, year.value)
    await loadAdvances()
    if (!current()) return
    // Zapsaná může být jen chyba obnovy předpisů, patří za výsledek.
    const loadError = advancesMsg.value
    const suggested = res.details.filter(d => d.suggested)
    const banked = advances.value.filter(a => a.status === 'paid' && a.paid_source === 'bank')
    const parts: string[] = []
    // Platby páruje už otevření stránky, samotná nula by vypadala jako neúspěch.
    if (res.matched || loadError) parts.push(t('taxReturn.advances_matched', { n: res.matched }))
    else if (banked.length) parts.push(t('taxReturn.advances_matched_already', { n: banked.length }))
    else if (!suggested.length) parts.push(t('taxReturn.advances_matched_none'))
    // F3: existující ruční hodnota se NEpřepisuje — návrh z banky se jen nabídne k ověření.
    if (res.skipped_existing.length) {
      const suggestions = res.skipped_existing
        .map(k => `${advanceKindLabel(k)}: ${formatMoney(res.totals[k], 'CZK')}`)
        .join(', ')
      parts.push(t('taxReturn.advances_suggestion_kept', { list: suggestions }))
    }
    if (res.details.some(d => d.amount_mismatch && !d.suggested) || banked.some(a => a.match_confidence === 'uncertain')) {
      parts.push(t('taxReturn.advances_amount_mismatch'))
    }
    if (suggested.length) {
      const list = suggested.map(d => t('taxReturn.advances_suggested_item', {
        due: formatDate(d.due_date), expected: formatMoney(d.expected_amount, 'CZK'), paid: formatMoney(d.paid_amount, 'CZK'),
      })).join('; ')
      parts.push(t('taxReturn.advances_suggested', { list }))
      // První záloha období (u kalendářního roku březnová) může mít předpis v tabulce předchozího roku.
      if (!loadError && suggested.some(d => !advances.value.some(a => a.id === d.schedule_id))) {
        parts.push(t('taxReturn.advances_suggested_previous', { previous: fiscalPeriodLabel(previousPeriod(year.value)), year: fiscalPeriodLabel(year.value) }))
      }
    }
    advancesMsg.value = [...parts, loadError].filter(Boolean).join(' ')
    await reloadAfterAction(!res.return_prefilled)
  })
}
function advanceKindLabel(k: string): string {
  return t(`taxReturn.advance_kind_${k}`)
}

// ── #43/#46 — rozhodnutí FÚ o výši záloh (§174) s rozsahem OD-DO, GLOBÁLNĚ napříč roky ──
const overridesList = ref<AdvanceOverride[]>([])
const allSchedules = ref<AdvanceSchedule[]>([])
const overridesLoading = ref(false)
const overridesBusy = ref(false)
const overridesMsg = ref('')
// null = žádná editace; 0 = zakládá se nové rozhodnutí; >0 = upravuje se existující dle id.
const editingOverrideId = ref<number | null>(null)
const overrideForm = reactive<{ amount: number | ''; periodicity: AdvancePeriodicity; effective_from: string; effective_to: string; note: string }>({
  amount: 0, periodicity: 'quarterly', effective_from: '', effective_to: '', note: '',
})
async function loadOverridesOverview() {
  if (type.value !== 'po') { overridesList.value = []; allSchedules.value = []; return }
  overridesLoading.value = true
  try {
    const res = await taxReturnApi.advanceOverrides(type.value, year.value)
    overridesList.value = res.overrides
    allSchedules.value = res.schedules
  } catch { overridesList.value = []; allSchedules.value = [] } finally { overridesLoading.value = false }
}
const overrideUnreadable = ref(false)
const unreadableOverrideDates = reactive(new Set<string>())
/** Nový klíč formulář založí znovu, aby v něm nezůstal nečitelný text z předchozí úpravy. */
const overrideFormKey = ref(0)
function overrideAmountError(): string {
  const key = amountProblem('advance', overrideForm.amount, overrideUnreadable.value)
    || (overrideForm.amount === '' ? 'taxReturn.amount_error.required_advance' : '')
  return key && t(key)
}
function openNewOverride() {
  overrideUnreadable.value = false
  overrideFormKey.value++
  editingOverrideId.value = 0
  overrideForm.amount = 0
  overrideForm.periodicity = 'quarterly'
  overrideForm.effective_from = (type.value === 'po' && periodBound('starts_on')) || `${year.value}-01-01`
  overrideForm.effective_to = ''
  overrideForm.note = ''
}
function openEditOverride(o: AdvanceOverride) {
  overrideUnreadable.value = false
  overrideFormKey.value++
  editingOverrideId.value = o.id
  overrideForm.amount = o.amount
  overrideForm.periodicity = o.periodicity
  overrideForm.effective_from = o.effective_from
  overrideForm.effective_to = o.effective_to ?? ''
  overrideForm.note = o.note ?? ''
}
// Nepřepočtené roky: server je po změně rozhodnutí vrátí jednou, upozornění proto drží stránka.
const rebuildScope = () => `${supplierStore.currentSupplier?.id ?? 0}.${type.value}`
const { failures: rebuildFailures, record: recordRebuild } = useAdvanceRebuildFailures(rebuildScope)
async function retryRebuild(target: number) {
  const scope = rebuildScope()
  await runAdvancesAction(async current => {
    try {
      const counts = await taxReturnApi.generateAdvancesForPeriod(type.value, target)
      recordRebuild(scope, [target])
      if (current()) advancesMsg.value = generatedMessage(counts, target)
    } catch (e) {
      recordRebuild(scope, [], [{ year: target, code: apiErrorCode(e), message: apiErrorMessage(e) }])
      return
    }
    await loadAdvances()
    await reloadAfterAction(true)
  })
}
async function saveOverrideEntry() {
  const scope = rebuildScope()
  if (overrideForm.amount === '' || overrideAmountError() || unreadableOverrideDates.size) return
  overridesBusy.value = true
  overridesMsg.value = ''
  advancesMsg.value = ''
  try {
    const body = {
      amount: overrideForm.amount,
      periodicity: overrideForm.periodicity,
      effective_from: overrideForm.effective_from,
      effective_to: overrideForm.effective_to || null,
      note: overrideForm.note,
      source: 'fu_decision' as const,
    }
    const res = editingOverrideId.value && editingOverrideId.value > 0
      ? await taxReturnApi.updateAdvanceOverrideEntry(type.value, year.value, editingOverrideId.value, body)
      : await taxReturnApi.createAdvanceOverride(type.value, year.value, body)
    overridesList.value = res.overrides
    allSchedules.value = res.schedules
    editingOverrideId.value = null
    recordRebuild(scope, res.recalculated_years, res.failed_years)
    overridesMsg.value = t(res.failed_years?.length ? 'taxReturn.advances_override_saved_partial' : 'taxReturn.advances_override_saved')
    await loadAdvances()
    await reloadAfterAction(true)
  } catch (e) { overridesMsg.value = apiErrorMessage(e) } finally { overridesBusy.value = false }
}
async function deleteOverrideEntry(o: AdvanceOverride) {
  const scope = rebuildScope()
  overridesBusy.value = true
  overridesMsg.value = ''
  advancesMsg.value = ''
  try {
    const res = await taxReturnApi.deleteAdvanceOverrideEntry(type.value, year.value, o.id)
    overridesList.value = res.overrides
    allSchedules.value = res.schedules
    recordRebuild(scope, res.recalculated_years, res.failed_years)
    overridesMsg.value = t(res.failed_years?.length ? 'taxReturn.advances_override_deleted_partial' : 'taxReturn.advances_override_deleted')
    await loadAdvances()
    await reloadAfterAction(true)
  } catch (e) { overridesMsg.value = apiErrorMessage(e) } finally { overridesBusy.value = false }
}
function scheduleStatusLabel(a: AdvanceSchedule): string {
  if (a.status === 'paid') return t('taxReturn.advance_paid_status')
  if (a.is_overdue) return t('taxReturn.advance_overdue')
  return t('taxReturn.advance_planned')
}

// #42 — vygenerovat předpisy PRO tento rok (z draftu min. roku / z rozhodnutí FÚ).
async function generateAdvancesForPeriod() {
  const scope = rebuildScope()
  await runAdvancesAction(async current => {
    const target = year.value
    const counts = await taxReturnApi.generateAdvancesForPeriod(type.value, year.value)
    recordRebuild(scope, [target])
    if (current()) advancesMsg.value = generatedMessage(counts, target)
    await loadAdvances()
    await reloadAfterAction(true)
  })
}

// Ruční úprava výše + potvrzení úhrad.
const editingAmountId = ref<number | null>(null)
const editAmountValue = ref<number | ''>(0)
const editAmountUnreadable = ref(false)
function editAmountError(): string {
  const key = amountProblem('advance', editAmountValue.value, editAmountUnreadable.value)
  return key && t(key)
}
function startEditAmount(a: AdvanceSchedule) {
  editingAmountId.value = a.id
  editAmountValue.value = a.amount
  editAmountUnreadable.value = false
}
async function saveEditAmount(a: AdvanceSchedule) {
  if (editAmountError()) return
  await runAdvancesAction(async current => {
    const res = await taxReturnApi.updateAdvanceAmount(type.value, year.value, a.id, editAmountValue.value || 0)
    if (!current()) return
    advances.value = res.schedules
    editingAmountId.value = null
  })
}
/** Předpis s otevřeným zápisem skutečně zaplacené částky a data. */
const payingId = ref<number | null>(null)
const paymentErrors = ref<{ amount?: string; paid_on?: string }>({})
function startPayment(a: AdvanceSchedule) {
  editingAmountId.value = null
  paymentErrors.value = {}
  payingId.value = a.id
}
/** Bez `payment` se potvrdí částka a den, které předpis už má z banky. */
async function confirmAdvance(a: AdvanceSchedule, payment?: { amount: number; paidOn: string }) {
  paymentErrors.value = {}
  await runAdvancesAction(async current => {
    try {
      const res = await taxReturnApi.confirmAdvance(type.value, year.value, a.id, payment?.amount, payment?.paidOn)
      if (!current()) return
      advances.value = res.schedules
      payingId.value = null
      await reloadAfterAction(!res.return_prefilled)
    } catch (e) {
      const fields = (e as { response?: { data?: { error?: { fields?: { amount?: string; paid_on?: string } } } } }).response?.data?.error?.fields
      if (!payment || !(fields?.amount || fields?.paid_on)) throw e
      if (current()) paymentErrors.value = fields
    }
  })
}
async function unconfirmAdvance(a: AdvanceSchedule) {
  await runAdvancesAction(async current => {
    const res = await taxReturnApi.unconfirmAdvance(type.value, year.value, a.id)
    if (!current()) return
    advances.value = res.schedules
    await reloadAfterAction(!res.return_prefilled)
  })
}
async function confirmAllAdvances() {
  await runAdvancesAction(async current => {
    const kind: AdvanceKind | undefined = type.value === 'po' ? 'tax' : undefined
    const res = await taxReturnApi.confirmAllAdvances(type.value, year.value, kind)
    if (!current()) return
    advances.value = res.schedules
    advancesMsg.value = t('taxReturn.advances_confirmed_all', { n: res.confirmed })
    await reloadAfterAction(!res.return_prefilled)
  })
}

// ── Featura A — rekonciliace proti PODANÉMU přiznání (upload EPO XML DPPDP9) ──
const reconcileFile = ref<File | null>(null)
const reconcileResult = ref<ReconcileResult | null>(null)
const reconcileLoading = ref(false)
// Řádky II. oddílu a zvlášť tabulka B přílohy č. 1 (odpisy), má-li ji výpočet nebo podání.
const reconcileSections = computed(() => {
  const r = reconcileResult.value
  if (!r) return []
  const sections: { key: string, title: string, diff: ReconcileDiff }[] = [{ key: 'lines', title: '', diff: r.diff }]
  if (r.table_b && r.table_b.rows.length) sections.push({ key: 'table_b', title: t('taxReturn.reconcile_table_b_title'), diff: r.table_b })
  return sections
})
const reconcileError = ref('')
function onReconcileFileChange(e: Event) {
  const input = e.target as HTMLInputElement
  resetFilingPreview()
  reconcileFile.value = input.files?.[0] ?? null
}
async function runReconcile() {
  if (!reconcileFile.value || reconcileLoading.value || filedImportApplying.value) return
  const request = filingRequest
  reconcileLoading.value = true
  reconcileError.value = ''
  try {
    const result = await taxReturnApi.reconcile(year.value, reconcileFile.value, variant.value, seqParam())
    if (request === filingRequest) reconcileResult.value = result
  } catch (e) {
    if (request !== filingRequest) return
    reconcileError.value = apiErrorMessage(e)
    reconcileResult.value = null
  } finally {
    if (request === filingRequest) reconcileLoading.value = false
  }
}
function extraEntries(extra: Record<string, { value: number; label: string }>): Array<{ key: string; value: number; label: string }> {
  return Object.entries(extra).map(([key, v]) => ({ key, value: v.value, label: v.label }))
}

// ── Převzetí podaného přiznání (EPO XML) do vstupů přiznání a evidence ztrát ──
const filedImport = ref<FiledImportResult | null>(null)
const filedImportLoading = ref(false)
const filedImportApplying = ref(false)
const filedImportMsg = ref('')
let filingRequest = 0
function resetFilingPreview() {
  filingRequest++
  reconcileResult.value = null
  reconcileError.value = ''
  reconcileLoading.value = false
  filedImport.value = null
  filedImportMsg.value = ''
  filedImportLoading.value = false
}
const filingDirty = computed(() => hasUnsavedEdits() || hasInvalidItems() || hasInvalidAmounts())
const canApplyFiling = computed(() => !!reconcileFile.value && !!filedImport.value && !filedImport.value.blocked
  && !filedImport.value.status && !filedImportApplying.value && !filedImportLoading.value && !loading.value
  && !saving.value && !filingDirty.value && !isFinal.value && auth.canWrite('reports'))
async function previewFiledImport() {
  if (!reconcileFile.value || filedImportApplying.value || filedImportLoading.value) return
  const request = filingRequest
  filedImport.value = null
  filedImportLoading.value = true
  reconcileError.value = ''
  filedImportMsg.value = ''
  try {
    const preview = await taxReturnApi.filedImportPreview(year.value, reconcileFile.value, variant.value, seqParam())
    if (request === filingRequest) filedImport.value = preview
  } catch (e) {
    if (request !== filingRequest) return
    reconcileError.value = apiErrorMessage(e)
    filedImport.value = null
  } finally {
    if (request === filingRequest) filedImportLoading.value = false
  }
}
async function applyFiledImport() {
  if (!reconcileFile.value || !filedImport.value || !canApplyFiling.value) return
  if (filedImport.value.current.exists && !window.confirm(t('taxReturn.filed_import_confirm_replace'))) return
  const request = filingRequest
  filedImportApplying.value = true
  reconcileError.value = ''
  try {
    const res = await taxReturnApi.filedImport(year.value, reconcileFile.value, variant.value, seqParam(), filedImport.value.current.row_version)
    if (request !== filingRequest) return
    resetFilingPreview()
    filedImport.value = res
    filedImportMsg.value = t('taxReturn.filed_import_done_' + (res.status ?? 'created'))
    await load()
  } catch (e) {
    if (request !== filingRequest) return
    if (needsReload(e)) {
      resetFilingPreview()
      await load()
    }
    reconcileError.value = apiErrorMessage(e)
  } finally {
    filedImportApplying.value = false
  }
}
async function cancelFiledImport(target: Pick<FiledImportConflict, 'year' | 'variant' | 'variant_seq' | 'row_version'>) {
  if (filedImportApplying.value || saving.value || loading.value || filingDirty.value) return
  if (!window.confirm(t('taxReturn.filed_import_cancel_confirm', { year: fiscalPeriodLabel(target.year) }))) return
  const current = state.value?.return
  const isCurrent = current?.year === target.year && current.variant === target.variant && current.variant_seq === target.variant_seq
  const showPreview = !!filedImport.value && !filedImport.value.status
  filedImportApplying.value = true
  reconcileError.value = ''
  try {
    await taxReturnApi.cancelFiledImport(target.year, target.variant, target.variant_seq, target.row_version)
    toast.success(t('taxReturn.filed_import_cancelled', { year: fiscalPeriodLabel(target.year) }))
    if (isCurrent) await load()
  } catch (e) {
    if (isCurrent && needsReload(e)) await load()
    toast.error(apiErrorMessage(e))
  } finally {
    filedImportApplying.value = false
  }
  if (showPreview) await previewFiledImport()
}
function openConflict(target: FiledImportConflict) {
  requestedReturn = null
  year.value = target.year
  dodatecneSeq.value = target.variant === 'dodatecne' ? target.variant_seq : 0
  variant.value = target.variant
  activeTab.value = 'upravy'
}
type ProposedItem = { text: string; amount: number; line?: number }
function proposedItems(key: 'manual_increase_items' | 'manual_decrease_items'): ProposedItem[] {
  const items = filedImport.value?.proposed[key]
  return Array.isArray(items) ? (items as ProposedItem[]) : []
}
const proposedScalars = computed<Array<{ key: string; value: number }>>(() => {
  const p = filedImport.value?.proposed ?? {}
  const labels: Record<string, string> = {
    loss_carryforward: 'loss_carryforward', rnd_deduction: 'rnd_deduction', education_deduction: 'education_deduction',
    donations: 'donations', disabled_employees_avg: 'disabled_avg', disabled_employees_severe_avg: 'disabled_severe_avg',
    stopped_execution_credit: 'stopped_execution_credit', tax_paid_advances: 'tax_paid_advances',
  }
  return Object.entries(labels)
    .filter(([key]) => Number(p[key] ?? 0) > 0)
    .map(([key, label]) => ({ key: label, value: Number(p[key]) }))
})
const INCREASE_ITEM_LINES = [20, 30, 40, 61, 65]
const DECREASE_ITEM_LINES = [100, 101, 109, 110, 111, 112, 120, 130, 140, 160, 161, 165]
const filedSource = computed(() => {
  const src = state.value?.return.inputs.filed_source
  return src && typeof src === 'object' ? (src as { forma?: string; imported_at?: string }) : null
})

// Sledování změn ve vstupech → dirty.
watch(inputs, () => { if (state.value) dirty.value = true }, { deep: true })
watch(profile, () => { if (state.value) profileDirty.value = true }, { deep: true })
// Když aktuální rok není mezi nabízenými obdobími (DPPO hospodářský rok), přepni na nejnovější.
watch(yearSelectOptions, (opts) => {
  if (opts.length > 0 && !opts.some(o => o.value === year.value)) {
    year.value = opts.find(o => o.value === fiscalPeriodYear(year.value))?.value ?? opts[0].value
  }
})
watch([type, year, variant, dodatecneSeq], resetFilingPreview, { flush: 'sync' })
// Předpisy jiného roku nesmí zůstat na obrazovce: akce nad tabulkou posílají už nový rok.
watch([type, year], () => {
  advancesMsg.value = ''
  advances.value = []
  editingAmountId.value = null
  payingId.value = null
})
watch([type, year, variant], async () => { insurance.value = null; await load(); await loadOverridesOverview() })
watch([variant, dodatecneSeq], writeReturnQuery)
// Odkaz na jiné přiznání otevřené stránky. V KeepAlive jsou vidět i cizí adresy, platí jen vlastní.
watch([() => route.path, () => route.query.variant, () => route.query.seq], async () => {
  if (route.path !== ownPath) return
  const requested = returnFromQuery()
  if (requested.variant === variant.value && (requested.seq === 0 || requested.seq === dodatecneSeq.value)) return
  if (!await canLeaveForm()) return writeReturnQuery()
  requestedReturn = requested.variant === 'radne' ? null : requested
  if (variant.value === 'radne') await load()
  else variant.value = 'radne'
})
onMounted(async () => {
  if (supplierStore.currentSupplier?.accounting_mode !== 'tax_evidence') {
    try { periods.value = await accountingApi.listPeriods() } catch { /* bez práva k účetním obdobím */ }
  }
  await load()
  await loadOverridesOverview()
})

// Předfinalizační kontrola (i blokující) závisí na kartách majetku a deníku, které se mění
// jinde: po návratu na stránku (KeepAlive), do záložky prohlížeče nebo do záložky přiznání
// se načte znovu, aby tlačítko Finalizovat nezůstalo zakázané podle starého stavu.
async function refreshPrefinalize() {
  if (loading.value || saving.value) return
  // Důvod blokace se opravuje na jiné stránce (rozhodnutí o výsledku, zjištění podkladů, posouzení): po návratu už nemusí platit.
  if (!state.value && (errorCode.value === PENDING_RESULT_CODE || errorCode.value.startsWith('nonprofit_'))) return load()
  if (!state.value || isFinal.value) return
  const draft = state.value
  const shown = FIXED_ELSEWHERE.has(errorCode.value) ? error.value : ''
  const same = () => shown !== '' && state.value === draft && !saving.value && !loading.value && error.value === shown
  try {
    const check = await taxReturnApi.prefinalizeCheck(type.value, year.value, variant.value, seqParam())
    // Mezitím načtenému přiznání jiného roku nebo varianty výsledek nepatří.
    if (state.value !== draft || isFinal.value) return
    draft.prefinalize_check = check
    const cleared = same()
    // Základ dodatečného mění i podání zaznamenané jinde, jeho návrh a upozornění se proto načtou při každém návratu.
    // Při jiné hlášce zůstane zobrazená částka, změnu pak ohlásí uložení.
    if (!cleared && (variant.value !== 'dodatecne' || error.value !== '')) return
    const current = () => cleared ? same() : state.value === draft && !saving.value && !loading.value
    // Kontrola daň znovu spočítala, důvod tedy pominul. Bez rozepsaných změn se načtou i nové částky, jinak vstupy zůstávají.
    // Načítá se bez `loading`, aby se neodpojila stránka s dalšími rozepsanými formuláři.
    const known = shownKnown()
    if (!hasUnsavedEdits()) {
      const fresh = await taxReturnApi.get(type.value, year.value, variant.value, seqParam())
      if (!current()) return
      if (!hasUnsavedEdits()) {
        state.value = fresh
        hydrateInputs(fresh.return.inputs, fresh.last_known_tax_suggested)
        hydrateProfile((fresh.podklady.profile as Record<string, any>) ?? {})
      }
    }
    if (cleared) {
      error.value = ''
      errorCode.value = ''
    }
    if (!hasUnsavedEdits() && shownKnown() !== known) noteKnownChange(known)
  } catch (e) {
    // Kontrola zůstane podle posledního načtení. Skončila-li jiným důvodem, původní už neplatí; výpadek hlášku nemění.
    if (same() && apiErrorCode(e) && ((e as { response?: { status?: number } }).response?.status ?? 400) < 500) showError(e)
  }
}
useReturnRefresh(() => { void refreshPrefinalize() })
watch(activeTab, () => { void refreshPrefinalize() })

type ItemList = 'manual_increase_items' | 'manual_decrease_items' | 'donation_items'
function addItem(list: ItemList) {
  if (!Array.isArray(inputs[list])) inputs[list] = []
  // `kind` nese explicitní druh položky §23 (paušál na dopravu §24/2/zt); u darů se nepoužívá.
  inputs[list].push(list === 'donation_items' ? { text: '', amount: 0 } : { text: '', amount: 0, kind: '' })
}
function removeItem(list: ItemList, i: number | string) {
  inputs[list].splice(Number(i), 1)
}

const itemErrorId = useId()
const MAX_ITEMS = 200
const MAX_ITEM_AMOUNT = 1_000_000_000_000
/** Položky s textem, který prohlížeč nepřečte jako číslo: pole hlásí prázdnou hodnotu a uložila by se nula. */
const unreadableItems = reactive(new Set<object>())
function trackReadable(item: object, event: Event) {
  if ((event.target as HTMLInputElement).validity.badInput) unreadableItems.add(item)
  else unreadableItems.delete(item)
}
/** Vue po opuštění pole přepíše jeho obsah načtenou hodnotou. U nečitelného textu by ho smazalo a zbyla by jen chyba u prázdného pole. */
function keepUnreadable(event: Event) {
  if ((event.target as HTMLInputElement).validity.badInput) event.stopImmediatePropagation()
}
/** Důvod, proč server položku neuloží, nebo ''. Hranice jsou stejné jako na serveru: částka zaokrouhlená na 0,00 záporná není. */
function itemError(list: ItemList, item: { amount?: unknown }): string {
  const amount = Number(item.amount)
  const unreadable = unreadableItems.has(item)
  const negative = amount <= -0.005
  if (!unreadable && !negative && !(amount >= MAX_ITEM_AMOUNT + 0.005)) return ''
  // Přiznání 504 ruční úpravy základu nepřijímá, opravená položka by neprošla také.
  if (list !== 'donation_items' && state.value?.podklady.accounting_decree === '504') return t('taxReturn.item_error.nonprofit')
  if (unreadable) return t('taxReturn.item_error.not_number')
  if (!negative) return t('taxReturn.item_error.too_large')
  return t(({ donation_items: 'taxReturn.item_error.negative_donation', manual_increase_items: 'taxReturn.item_error.negative_increase',
    manual_decrease_items: 'taxReturn.item_error.negative_decrease' } as const)[list])
}
/** Pole mimo ruční položky s nečitelným textem: cesta ve vstupech, u § 10 klíč položky a pole. */
const unreadableFields = reactive(new Set<string>())
function markUnreadable(key: string, unreadable: boolean) {
  if (unreadable) unreadableFields.add(key)
  else unreadableFields.delete(key)
}
/** Datumová pole s nečitelným textem ({@link TaxDateInput}). Uzávěrka se ukládá zvlášť, proto má vlastní sadu. */
const unreadableDates = reactive(new Set<string>())
const unreadableClosingDates = reactive(new Set<string>())
const unreadableClosingFields = reactive(new Set<string>())
/** Zbylo po opuštění pole nečitelné datum? Při uložení může být kurzor ještě v poli; opuštění doplní dvouciferný rok a ukáže důvod. */
async function hasUnreadableDates(fields: Set<string>): Promise<boolean> {
  if (fields.size) (document.activeElement as HTMLElement | null)?.blur()
  if (!fields.size) return false
  await nextTick()
  for (const message of editSection.value?.querySelectorAll('[data-testid=date-error]') ?? []) {
    for (let box = message.closest('details'); box; box = box.parentElement?.closest('details') ?? null) box.open = true
  }
  return true
}
const editSection = ref<HTMLElement | null>(null)
function amountMessage(kind: AmountKind, value: unknown, key: string): string {
  const problem = amountProblem(kind, value, unreadableFields.has(key))
  return problem && t(problem)
}
function fieldError(path: string): string {
  const kind = returnAmountFields(type.value, variant.value)[path]
  return kind ? amountMessage(kind, path.split('.').reduce<any>((value, key) => value?.[key], inputs), path) : ''
}
/** Pole daňového profilu: řádek `null` je profil sám. Klíče nečitelných polí jsou oddělené od vstupů přiznání. */
function profileKey(row: object | null, field: string): string {
  return `profile:${row ? itemKey(row) + '.' : ''}${field}`
}
/** Nečitelná pole profilu, která jsou ještě ve formuláři. Odebraný řádek a skrytý výdaj uložení nebrání. */
function unreadableProfile(): string[] {
  if (type.value !== 'fo') return []
  const shown = new Set([
    ...PROFILE_NUMBERS.map(field => profileKey(null, field)),
    ...(profile.activities ?? []).flatMap(row => (row.expense_mode === 'actual' ? ['income', 'expenses', 'active_months'] : ['income', 'active_months']).map(field => profileKey(row, field))),
    ...(profile.children ?? []).map(row => profileKey(row, 'preschool_expenses')),
    ...(profile.spouse_claim ? ['spouse_claim.eligible_months', 'spouse_claim.own_income'].map(field => profileKey(null, field)) : []),
  ])
  return [...unreadableFields].filter(key => shown.has(key))
}
const PROFILE_NUMBERS = ['mortgage_interest', 'mortgage_months', 'pension_contrib', 'life_insurance', 'dip_contrib', 'long_term_care',
  'donations', 'disability_12_months', 'disability_3_months', 'ztpp_months', 'eet_surcharge_months', 'student_months']
/** Navázání číselného pole profilu: hláška a hlášení nečitelného textu. `path` je cesta v profilu, stejná jako v chybě serveru. */
function profileField(path: string, row: object | null = null, field = path) {
  const key = profileKey(row, field)
  return {
    error: unreadableFields.has(key) ? t('taxReturn.profile_not_number') : rejectedError(path),
    onUnreadable: (unreadable: boolean) => markUnreadable(key, unreadable),
  }
}
type AmountRow = Record<string, unknown>
function rowKey(item: AmountRow, field: string): string {
  return `row:${itemKey(item)}.${field}`
}
function rowError(list: string, item: AmountRow, field: string): string {
  return amountMessage(RETURN_ROW_FIELDS[type.value][list]![field]!, item[field], rowKey(item, field))
}
function tooManyS10Items(): boolean {
  const items = (inputs.s10_items ?? []) as AmountRow[]
  return items.length > MAX_ITEMS && items.filter(item => Number(item.income) || Number(item.expenses) || item.kind_code || item.code || String(item.text ?? '').trim()).length > MAX_ITEMS
}
function hasInvalidAmounts(): boolean {
  return Object.keys(returnAmountFields(type.value, variant.value)).some(path => fieldError(path) !== '')
    || (type.value === 'fo' && tooManyS10Items())
    || unreadableProfile().length > 0
    || Object.entries(RETURN_ROW_FIELDS[type.value]).some(([list, fields]) => ((inputs[list] ?? []) as AmountRow[])
      .some(item => Object.keys(fields).some(field => rowError(list, item, field) !== '')))
}
/** Prázdné řádky se neukládají, do počtu nepatří. */
function tooManyItems(list: ItemList): boolean {
  const items = (inputs[list] ?? []) as { text?: string; amount?: unknown }[]
  return items.length > MAX_ITEMS && items.filter(item => Number(item.amount) || item.text?.trim()).length > MAX_ITEMS
}

function listError(list: ItemList): string {
  if (!tooManyItems(list)) return ''
  if (list === 'donation_items') return t('taxReturn.item_error.too_many_donations')
  return t(state.value?.podklady.accounting_decree === '504' ? 'taxReturn.item_error.nonprofit' : 'taxReturn.item_error.too_many')
}
/** Ruční položky má ve formuláři jen DPPO. */
function hasInvalidItems(): boolean {
  return type.value === 'po' && (['donation_items', 'manual_increase_items', 'manual_decrease_items'] as const)
    .some(list => tooManyItems(list) || ((inputs[list] ?? []) as { amount?: unknown }[]).some(item => itemError(list, item) !== ''))
}

type DecreaseItem = { text: string; amount: number; kind?: string; line?: number }
const line130 = computed(() => ((inputs.manual_decrease_items ?? []) as DecreaseItem[])
  .filter(item => item.line === 130).reduce((sum, item) => sum + Number(item.amount || 0), 0))
/** Příjmy samostatného základu vyjme z obecného základu jednou položkou na ř. 130. */
function setLine130(amount: number) {
  const items = (inputs.manual_decrease_items ?? []) as DecreaseItem[]
  const first = items.find(item => item.line === 130)
  inputs.manual_decrease_items = items.filter(item => item.line !== 130 || item === first)
  if (first) {
    first.amount = amount
    unreadableItems.delete(first)
  }
  else inputs.manual_decrease_items.push({ text: t('taxReturn.foreign.line130_text'), amount, kind: '', line: 130 })
}

const actions = computed<ActionItem[]>(() => {
  const a: ActionItem[] = []
  if (!isFinal.value) {
    a.push({ key: 'save', label: t('taxReturn.save'), icon: 'check', tier: 'primary', variant: 'primary',
      show: auth.canWrite('reports'), disabled: (!dirty.value && !profileDirty.value) || saving.value || filedImportApplying.value, loading: saving.value, run: async () => { await save() } })
    a.push({ key: 'finalize', label: t('taxReturn.finalize'), icon: 'clipboardCheck', tier: 'secondary', variant: 'success',
      show: auth.canWrite('reports.finalize'), disabled: saving.value || prefinalize.value?.can_finalize === false,
      disabledReason: prefinalize.value?.can_finalize === false ? t('taxReturn.finalize_blocked') : undefined, run: finalize })
    a.push({ key: 'delete_draft', label: t('taxReturn.delete_draft'), icon: 'trash', tier: 'secondary', variant: 'danger',
      show: auth.canWrite('reports') && canDeleteDraft.value, disabled: saving.value || loading.value, run: deleteDraft })
  } else {
    a.push({ key: 'reopen', label: t('taxReturn.reopen'), icon: 'doc', tier: 'secondary', variant: 'warning',
      show: auth.canWrite('reports.reopen'), disabled: saving.value, run: reopen })
  }
  a.push({ key: 'xml', label: t(isFinal.value ? 'taxReturn.download_xml' : 'taxReturn.preview_xml'), icon: 'download', tier: 'secondary', variant: 'neutral', show: auth.canRead('reports.export'), run: downloadXml })
  a.push({ key: 'report_pdf', label: t('taxReturn.report_pdf'), icon: 'doc', tier: 'secondary', variant: 'neutral', show: auth.canRead('reports.export'), run: downloadReportPdf })
  return a
})

function tabLabel(k: TabKey): string { return t('taxReturn.tab_' + k) }
</script>

<template>
  <div class="max-w-5xl">
    <!-- Topbar -->
    <div class="flex items-center justify-between mb-4 gap-3 flex-wrap">
      <div>
        <h1 class="text-2xl font-semibold">{{ t('taxReturn.title') }}</h1>
        <p class="text-sm text-neutral-500 mt-0.5">{{ t('taxReturn.subtitle') }}</p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <AiAssistantContextButton v-if="state && variant === 'radne'" :disabled="loading" :context="{ kind: 'income_tax', year,
          date_from: podkladyPeriod?.starts_on, date_to: podkladyPeriod?.ends_on, intent: 'diagnose' }"
          :origin="assistantOrigin('/reports/income-tax', { ...route.query, year, type })" />
        <div class="inline-flex rounded-md border border-neutral-300 overflow-hidden text-sm">
          <button type="button" @click="type = 'fo'" :disabled="supplierType !== 'fo'" :class="type === 'fo' ? 'bg-primary-600 text-white' : 'bg-surface text-neutral-700'" class="px-3 h-9 disabled:opacity-40">DPFO</button>
          <button type="button" @click="type = 'po'" :disabled="supplierType !== 'po'" :class="type === 'po' ? 'bg-primary-600 text-white' : 'bg-surface text-neutral-700'" class="px-3 h-9 border-l border-neutral-300 disabled:opacity-40">DPPO</button>
        </div>
        <div class="inline-flex rounded-md border border-neutral-300 overflow-hidden text-sm">
          <button type="button" @click="selectVariant('radne')" :class="variant === 'radne' ? 'bg-primary-600 text-white' : 'bg-surface text-neutral-700'" class="px-3 h-9">{{ t('taxReturn.variant_radne') }}</button>
          <button type="button" @click="selectVariant('opravne')" :class="variant === 'opravne' ? 'bg-primary-600 text-white' : 'bg-surface text-neutral-700'" class="px-3 h-9 border-l border-neutral-300">{{ t('taxReturn.variant_opravne') }}</button>
          <button type="button" @click="selectVariant('dodatecne')" :class="variant === 'dodatecne' ? 'bg-primary-600 text-white' : 'bg-surface text-neutral-700'" class="px-3 h-9 border-l border-neutral-300">{{ t('taxReturn.variant_dodatecne') }}</button>
        </div>
        <select :value="year" @change="selectYear" data-testid="tax-return-year" class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
          <option v-for="o in yearSelectOptions" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select>
        <span v-if="podkladyPeriod" class="px-3 h-9 inline-flex items-center rounded-md text-xs text-neutral-600 bg-neutral-100 whitespace-nowrap"
          :title="t('taxReturn.period_range_hint')">
          {{ formatDate(podkladyPeriod.starts_on) }} – {{ formatDate(podkladyPeriod.ends_on) }}
        </span>
        <span v-if="state" class="px-3 h-9 inline-flex items-center rounded-md text-xs font-semibold"
          :class="isFinal ? 'bg-success-100 text-success-800 dark:bg-success-500/15' : 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300'">
          {{ isFinal ? t('taxReturn.status_final') : t('taxReturn.status_draft') }}
        </span>
      </div>
    </div>

    <AdvanceRebuildFailures :source-year="previousPeriod" :items="rebuildFailures" :type="type" :busy="advancesBusy || overridesBusy"
      @retry="retryRebuild" @dismiss="recordRebuild(rebuildScope(), [$event])" />

    <!-- Dodatečné přiznání: výběr pořadí č. N + časová osa podání za období (E8) -->
    <div v-if="state && variant === 'dodatecne'" class="bg-surface border border-neutral-200 rounded-lg p-3 mb-4">
      <div class="flex items-center gap-2 flex-wrap">
        <span class="text-xs uppercase text-neutral-500 mr-1">{{ t('taxReturn.dodatecne_seq_label') }}</span>
        <button v-for="d in dodatecneList" :key="d.variant_seq" type="button" @click="selectDodatecne(d.variant_seq)"
          class="px-2.5 h-8 rounded-md text-sm border whitespace-nowrap"
          :class="d.variant_seq === (state.return.variant_seq) ? 'bg-primary-600 text-white border-primary-600' : 'bg-surface text-neutral-700 border-neutral-300'">
          {{ t('taxReturn.dodatecne_nth', { n: d.variant_seq }) }}
          <span v-if="d.status === 'final'" class="ml-1 text-[10px] opacity-80">✓</span>
        </button>
        <button type="button" @click="newDodatecne" :disabled="openDodatecne > 0" :title="openDodatecne > 0 ? t('taxReturn.dodatecne_new_blocked', { n: openDodatecne }) : undefined" data-testid="dodatecne-new"
          class="px-2.5 h-8 rounded-md text-sm border border-dashed border-primary-400 text-primary-600 whitespace-nowrap disabled:opacity-40">
          + {{ t('taxReturn.dodatecne_new') }}
        </button>
      </div>
      <ol v-if="dodatecneList.length" class="mt-3 border-t border-neutral-100 pt-2 space-y-1 text-xs text-neutral-500">
        <li v-for="d in dodatecneList" :key="'tl'+d.variant_seq" class="flex items-center gap-2 flex-wrap">
          <span class="font-mono">{{ t('taxReturn.dodatecne_nth', { n: d.variant_seq }) }}</span>
          <span class="px-1.5 py-0.5 rounded" :class="d.status === 'final' ? 'bg-success-50 text-success-800' : 'bg-amber-100 text-amber-700'">
            {{ d.status === 'final' ? t('taxReturn.status_final') : t('taxReturn.status_draft') }}
          </span>
          <span v-if="d.submitted_at">· {{ t('taxReturn.dodatecne_submitted_at') }}: {{ d.submitted_at }}</span>
          <span v-else-if="d.updated_at">· {{ t('taxReturn.dodatecne_updated_at') }}: {{ d.updated_at }}</span>
        </li>
      </ol>
    </div>

    <p v-if="state && !isFinal && inheritedFrom" class="bg-warning-50 border border-warning-500/40 rounded-lg px-4 py-3 mb-4 text-sm" data-testid="inherited-inputs">
      {{ t('taxReturn.inherited_inputs', { source: inheritedFrom }) }}
    </p>

    <ActionBar v-if="state" :actions="actions" class="mb-4" />

    <InvalidReturnInputs v-if="state" :items="state.invalid_inputs ?? []" :can-edit="auth.canWrite('reports') && !isFinal" :busy="saving || loading"
      :reduction-route="reductionRoute" :reduction-target="nonprofitLinkTarget" saves-page @remove="removeInvalidInput" />

    <div v-if="state && unsupportedCases.length" class="bg-surface border border-warning-500/40 rounded-lg p-4 mb-4">
      <div class="flex items-center justify-between mb-1 flex-wrap gap-2">
        <span class="text-sm font-semibold">{{ t('taxReturn.unsupported_title') }}</span>
        <span class="text-xs">
          <span v-if="unsupportedCases.length" class="text-warning-700 ml-2">{{ t('taxReturn.unsupported_warning_count', { n: unsupportedCases.length }) }}</span>
        </span>
      </div>
      <p class="text-xs text-neutral-500 mb-3">
        {{ t('taxReturn.unsupported_warning_hint') }}
      </p>
      <ul class="space-y-2">
        <li v-for="c in unsupportedCases" :key="c.key"
          class="border border-warning-500/40 bg-warning-50 text-warning-700 rounded-md p-2.5 text-sm">
          <div class="text-xs font-semibold uppercase mb-1">{{ t('taxReturn.unsupported_warning_badge') }}</div>
          <div>{{ caseText(c, 'message') }}</div>
          <div class="text-xs mt-1 opacity-90"><strong>{{ t('taxReturn.unsupported_action') }}:</strong> {{ caseText(c, 'action') }}</div>
          <div v-if="RETURN_TYPE_CASES.includes(c.key) && canChooseReturnType" class="mt-2 flex flex-wrap gap-2" data-testid="return-type-actions">
            <button v-for="code in ['M', 'A', 'L']" :key="code" type="button" :disabled="saving || loading" :class="[btnOutline('primary'), 'whitespace-nowrap']" :data-testid="`return-type-choose-${code}`" @click="chooseReturnType(code)">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
              {{ t(`taxReturn.return_type_choose_${code}`) }}
            </button>
            <button v-if="c.key === 'unsupported_return_type_undecided' && supplierStore.currentSupplier?.ic" type="button" :disabled="foundationBusy || saving || loading" :class="[btnOutline('neutral'), 'whitespace-nowrap']" data-testid="return-type-ares" @click="verifyFoundation">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.search" /></svg>
              {{ t('taxReturn.return_type_ares') }}
            </button>
          </div>
          <div v-else-if="c.key === 'unsupported_return_type_before_foundation'" class="mt-2">
            <RouterLink :to="accountingPeriodRoute(year)" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-testid="return-type-period">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
              {{ t('taxReturn.return_type_open_period') }}
            </RouterLink>
          </div>
          <div v-else-if="c.key === 'unsupported_taxpayer_type_unsupported'" class="mt-2">
            <RouterLink :to="{ name: 'admin-settings', query: { tab: 'accounting' }, hash: '#settings-accounting-decree' }" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-testid="taxpayer-type-settings">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
              {{ t('taxReturn.check_open_settings') }}
            </RouterLink>
          </div>
        </li>
      </ul>
    </div>

    <!-- E10 — předfinalizační kontrolní checklist („závěrková kontrola účetní") -->
    <div v-if="state && prefinalize" class="bg-surface border rounded-lg p-4 mb-4"
      :class="regularSummary.warning > 0 ? 'border-warning-500/40' : 'border-neutral-200'">
      <div class="flex items-center justify-between mb-3 flex-wrap gap-2">
        <span class="text-sm font-semibold">{{ t('taxReturn.prefinalize_title') }}</span>
        <span class="text-xs">
          <span class="text-success-800">{{ regularSummary.ok }} {{ t('taxReturn.check_ok') }}</span>
          <span v-if="regularSummary.warning" class="text-warning-700 ml-2">{{ regularSummary.warning }} {{ t('taxReturn.check_warning') }}</span>
          <span v-if="regularSummary.blocker" class="text-danger-700 ml-2" data-test="prefinalize-blockers">{{ regularSummary.blocker }} {{ t('taxReturn.check_blocker') }}</span>
        </span>
      </div>
      <ul class="space-y-2">
        <li v-for="c in regularChecks" :key="c.key" class="border rounded-md p-2.5 text-sm" :class="checkTone(c)">
          <div class="flex items-center justify-between gap-2">
            <span class="font-medium">{{ checkTitle(c.key) }}</span>
            <span class="text-xs font-semibold uppercase">{{ checkStatusLabel(c) }}</span>
          </div>
          <div class="text-xs mt-1 opacity-90">
            <template v-if="c.value?.reason === 'check_failed'">
              {{ t('taxReturn.check_failed') }}
            </template>
            <template v-else-if="c.key === 'period_status'">
              {{ t(c.value?.filed_import ? 'taxReturn.check_period_missing_blocked' : 'taxReturn.check_period_' + ((c.value?.status as string) || 'na')) }}
              <div v-if="!c.ok && !c.na" class="mt-1 flex flex-wrap gap-2">
                <RouterLink :to="accountingPeriodRoute(year)" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-testid="period-status-link">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
                  {{ t(c.value?.status === 'missing' ? 'taxReturn.check_period_create' : 'taxReturn.check_period_open_closing') }}
                </RouterLink>
                <button v-if="c.value?.filed_import" type="button" @click="goToFiledImport" :class="[btnOutline('neutral'), 'whitespace-nowrap']" data-testid="period-status-filed-import">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.upload" /></svg>
                  {{ t('taxReturn.check_period_filed_import') }}
                </button>
              </div>
            </template>
            <template v-else-if="c.key === 'depreciation_551' && !c.na">
              551: {{ formatMoney(Number(c.value?.turnover ?? 0), 'CZK') }} · {{ t('taxReturn.check_dep_entries') }}: {{ formatMoney(Number(c.value?.accounting_entries ?? 0), 'CZK') }}
              <span v-if="!c.ok"> · {{ t('taxReturn.check_diff') }}: {{ formatMoney(Number(c.value?.diff ?? 0), 'CZK') }}</span>
              <div v-if="depreciationDuplicates(c).length">
                {{ t('taxReturn.check_dep_duplicates') }}: {{ depreciationDuplicates(c).map((d) => d.inventory_number + ' ' + formatMoney(d.amount, 'CZK')).join(', ') }}
              </div>
              <div v-if="!c.ok" class="mt-1 flex flex-wrap gap-2">
                <RouterLink :to="{ name: 'accounting-assets' }" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-testid="depreciation-551-assets">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
                  {{ t('taxReturn.check_dep_open_assets') }}
                </RouterLink>
                <RouterLink :to="{ name: 'accounting-journal', query: { account_from: '551', account_to: '551', date_from: periodBound('starts_on'), date_to: periodBound('ends_on') } }" :class="[btnOutline('neutral'), 'whitespace-nowrap']" data-testid="depreciation-551-journal">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.table" /></svg>
                  {{ t('taxReturn.check_dep_open_journal') }}
                </RouterLink>
              </div>
            </template>
            <template v-else-if="c.key === 'draft_assets_551' && !c.na">
              {{ t('taxReturn.check_draft_assets_detail', { count: Number(c.value?.assets ?? 0), amount: formatMoney(Number(c.value?.amount ?? 0), 'CZK') }) }}
              <RouterLink v-if="!c.ok" :to="{ name: 'accounting-assets', query: { status: 'taken_over_draft', taken_over_year: String(year) } }"
                :class="[btnOutline('primary'), 'whitespace-nowrap mt-1']" data-testid="draft-assets-resolve">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.play" /></svg>
                {{ t('taxReturn.check_draft_assets_resolve') }}
              </RouterLink>
            </template>
            <template v-else-if="c.key === 'donations_543' && !c.na">
              543: {{ formatMoney(Number(c.value?.turnover ?? 0), 'CZK') }} · {{ t('taxReturn.donations') }}: {{ formatMoney(Number(c.value?.donations_input ?? 0), 'CZK') }}
              <span v-if="!c.ok"> · {{ t('taxReturn.check_diff') }}: {{ formatMoney(Number(c.value?.diff ?? 0), 'CZK') }}</span>
              <div v-if="!c.ok && !isFinal" class="mt-1 flex flex-wrap items-center gap-2">
                <button v-if="!(inputs.donation_items || []).length" type="button" :class="[btnOutline('success'), 'whitespace-nowrap']" data-testid="donations-543-apply" @click="applyDonations543(Number(c.value?.turnover ?? 0))">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                  {{ t('taxReturn.check_donations_apply') }}
                </button>
                <button v-else type="button" :class="[btnOutline('primary'), 'whitespace-nowrap']" @click="switchTab('upravy')">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
                  {{ t('taxReturn.check_donations_open_items') }}
                </button>
              </div>
            </template>
            <template v-else-if="c.key === 'vh_vs_statement' && !c.na">
              {{ t('taxReturn.po_vh') }}: {{ formatMoney(Number(c.value?.return_vh ?? 0), 'CZK') }} · {{ t('taxReturn.check_statement_vh') }}: {{ formatMoney(Number(c.value?.statement_vh ?? 0), 'CZK') }}
            </template>
            <template v-else-if="c.key === 'balance_sheet_balanced' && !c.na">
              {{ t('taxReturn.check_balance_assets') }}: {{ formatMoney(Number(c.value?.assets ?? 0), 'CZK') }} · {{ t('taxReturn.check_balance_liabilities') }}: {{ formatMoney(Number(c.value?.liabilities ?? 0), 'CZK') }}
              <template v-if="!c.ok">
                · {{ t('taxReturn.check_diff') }}: {{ formatMoney(Number(c.value?.diff ?? 0), 'CZK') }}
                <div>{{ c.value?.prior_year ? t('taxReturn.check_balance_prior_open', { year: fiscalPeriodLabel(Number(c.value.prior_year)) }) : t('taxReturn.check_balance_unknown') }}</div>
                <div class="mt-1 flex flex-wrap gap-2">
                  <RouterLink v-if="c.value?.prior_year" :to="accountingPeriodRoute(Number(c.value.prior_year))" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-testid="balance-sheet-prior-period">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
                    {{ t('taxReturn.check_balance_open_prior', { year: fiscalPeriodLabel(Number(c.value.prior_year)) }) }}
                  </RouterLink>
                  <RouterLink :to="{ name: 'accounting-balance-sheet', query: { period_id: String(c.value?.period_id ?? '') } }" :class="[btnOutline(c.value?.prior_year ? 'neutral' : 'primary'), 'whitespace-nowrap']" data-testid="balance-sheet-open">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.table" /></svg>
                    {{ t('taxReturn.check_balance_open_sheet') }}
                  </RouterLink>
                </div>
              </template>
            </template>
            <template v-else-if="c.key === 'closing_entries_misclassified' && !c.na">
              <span v-if="!c.ok">{{ t('taxReturn.check_closing_entries_misclassified_detail', { count: Number(c.value?.count ?? 0), amount: formatMoney(Number(c.value?.amount ?? 0), 'CZK') }) }}</span>
              <ClosingEntriesMisclassified :value="c.value" :ok="c.ok" @changed="load" />
            </template>
            <template v-else-if="c.key === 'non_deductible_accounts' && !c.na">
              <div>{{ t('taxReturn.check_total') }}: {{ formatMoney(Number(c.value?.total ?? 0), 'CZK') }}</div>
              <ul class="mt-1 space-y-0.5">
                <li v-for="a in ((c.value?.accounts as any[]) || [])" :key="a.account_id" class="font-mono flex justify-between">
                  <span>{{ a.account_code }} - {{ a.name }}</span><span>{{ formatMoney(a.turnover, 'CZK') }}</span>
                </li>
              </ul>
            </template>
            <template v-else-if="c.key === 'vat_returns_filed'">
              <span v-if="c.na">{{ t('taxReturn.check_vat_not_payer') }}</span>
              <span v-else>{{ t('taxReturn.check_vat_' + (c.value?.frequency as string)) }} ·
                {{ t('taxReturn.check_vat_submitted', { n: ((c.value?.submitted as any[]) || []).length, total: c.value?.expected }) }}
                <span v-if="!c.ok"> · {{ t('taxReturn.check_vat_missing') }}: {{ ((c.value?.missing as any[]) || []).join(', ') }}</span>
              </span>
              <div v-if="!c.ok && c.value?.remedy" class="mt-1 flex flex-wrap items-center gap-2">
                <span class="text-xs text-neutral-500">{{ t('taxReturn.check_vat_remedy_hint') }}</span>
                <RouterLink :to="{ name: 'reports-submissions', query: { record_external: '1', periodicity: (c.value.remedy as any).periodicity, from: (c.value.remedy as any).from, to: (c.value.remedy as any).to } }"
                  :class="btnOutline('success')" class="whitespace-nowrap" data-test="vat-returns-record-external">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                  {{ t('taxReturn.check_vat_record_external') }}
                </RouterLink>
              </div>
            </template>
            <template v-else-if="c.key === 'loss_allocation' && !c.ok">
              {{ c.value?.message }}
              <div class="mt-1">
                <button type="button" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-testid="loss-allocation-open" @click="switchTab('upravy')">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
                  {{ t('taxReturn.check_loss_allocation_open') }}
                </button>
              </div>
            </template>
            <template v-else-if="c.key === 'invalid_inputs' && !c.ok">
              <ul class="space-y-0.5"><li v-for="(issue, i) in ((c.value?.issues as string[]) || [])" :key="i">{{ issue }}</li></ul>
            </template>
            <template v-else-if="(c.key === 'cost_corrections' || c.key === 'cost_corrections_review') && !c.ok">
              <ul class="space-y-1">
                <li v-for="issue in ((c.value?.issues as string[]) || [])" :key="issue" data-testid="cost-corrections-issue">
                  {{ issue }}
                  <ul class="space-y-0.5">
                    <li v-for="(item, i) in ((c.value?.items as any[]) || []).filter((item) => item.issue === issue)" :key="i">{{ [item.document, formatDate(item.date), item.account_code].filter(Boolean).join(' · ') }} · {{ formatMoney(item.amount, 'CZK') }}</li>
                  </ul>
                </li>
              </ul>
              <div v-if="auth.canRead('accounting') && c.value?.period_id" class="mt-1">
                <RouterLink :to="{ name: 'accounting-nonprofit-tax', params: { id: String(c.value.period_id) } }" :target="nonprofitLinkTarget" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-testid="cost-corrections-open">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
                  {{ t('taxReturn.check_cost_corrections_open') }}
                </RouterLink>
              </div>
            </template>
            <template v-else-if="c.key === 'deduction_deadline' && !c.ok">
              <ul class="space-y-0.5"><li v-for="issue in ((c.value?.issues as string[]) || [])" :key="issue">{{ issue }}</li></ul>
              <div class="mt-1">
                <button type="button" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-testid="deduction-deadline-open" @click="switchTab('upravy')">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
                  {{ t('taxReturn.check_deduction_deadline_open') }}
                </button>
              </div>
            </template>
            <template v-else-if="c.key === 'accounting_decree_xml' && !c.ok">
              {{ t('taxReturn.check_accounting_decree_xml_detail', { decree: String(c.value?.decree ?? '') }) }}
              <div class="mt-1">
                <RouterLink :to="{ name: 'admin-settings', query: { tab: 'accounting' }, hash: '#settings-accounting-decree' }" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-testid="accounting-decree-settings">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
                  {{ t('taxReturn.check_open_settings') }}
                </RouterLink>
              </div>
            </template>
            <template v-else-if="c.key === 'nonprofit_notes' && !c.ok">
              {{ t('taxReturn.check_nonprofit_notes_missing', { count: Number(c.value?.missing ?? 0) }) }}
              <div v-if="c.value?.period_id && auth.canRead('accounting')" class="mt-1">
                <RouterLink :to="{ name: 'accounting-statement-notes', params: { id: String(c.value.period_id) } }" :target="nonprofitLinkTarget" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-testid="nonprofit-notes-open">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
                  {{ t('taxReturn.check_nonprofit_notes_open') }}
                </RouterLink>
              </div>
            </template>
            <template v-else-if="c.key === 'legal_form' && !c.ok">
              {{ t('taxReturn.check_legal_form_missing') }}
              <div class="mt-1">
                <RouterLink :to="{ name: 'admin-settings', query: { tab: 'company' }, hash: '#settings-legal-form' }" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-testid="legal-form-settings">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
                  {{ t('taxReturn.check_legal_form_open_settings') }}
                </RouterLink>
              </div>
            </template>
            <template v-else-if="c.key === 'corporate_signer' && !c.ok">
              {{ t('taxReturn.check_corporate_signer_missing') }}
              <div class="mt-1">
                <RouterLink :to="{ name: 'admin-settings', query: { tab: 'accounting' }, hash: '#settings-signer' }" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-testid="corporate-signer-settings">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
                  {{ t('taxReturn.check_corporate_signer_open_settings') }}
                </RouterLink>
              </div>
            </template>
            <template v-else-if="c.key === 'dpfo_expense_mode' && !c.ok">
              {{ t('taxReturn.check_expense_mode_default', { rate: Number(c.value?.expense_rate ?? 60) }) }}
            </template>
            <template v-else-if="c.value?.message">
              {{ c.value.message }}<span v-if="Number(c.value?.count ?? 0) > 1"> · {{ t('taxReturn.check_issue_count', { n: Number(c.value?.count) }) }}</span>
            </template>
            <template v-else-if="c.key === 'tax_office_code' && !c.ok">
              {{ t('taxReturn.check_tax_office_detail', { office: String(c.value?.office || '—'), workplace: String(c.value?.workplace || '—') }) }}
            </template>
            <div v-if="!c.ok && c.key === 'tax_office_code'" class="mt-1 flex flex-wrap items-center gap-2">
              <RouterLink :to="{ name: 'admin-settings', query: { tab: 'accounting' } }"
                :class="[btnOutline('primary'), 'whitespace-nowrap']" data-test="prefinalize-open-settings">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
                {{ t('taxReturn.check_open_settings') }}
              </RouterLink>
            </div>
            <div v-if="!c.ok && !c.na && (PROFILE_CHECKS.has(c.key) || CASH_JOURNAL_CHECKS.has(c.key))" class="mt-1 flex flex-wrap items-center gap-2">
              <button v-if="PROFILE_CHECKS.has(c.key)" type="button" @click="switchTab('upravy')"
                :class="[btnOutline('primary'), 'whitespace-nowrap']" data-test="prefinalize-open-profile">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
                {{ t('taxReturn.check_open_profile') }}
              </button>
              <RouterLink v-else :to="cashJournalLink(c)"
                :class="[btnOutline('primary'), 'whitespace-nowrap']" data-test="prefinalize-open-cash-journal">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
                {{ t('taxReturn.check_open_cash_journal') }}
              </RouterLink>
            </div>
          </div>
        </li>
      </ul>
    </div>

    <!-- Decentní nota (nahrazuje MVP mega-disclaimer) -->
    <div class="bg-neutral-50 border border-neutral-200 rounded-md p-3 mb-4 text-xs text-neutral-500">
      {{ t('taxReturn.advisory_note') }}
    </div>

    <div v-if="loading" class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-8 text-center text-neutral-400">{{ t('common.loading') }}…</div>
    <div v-else-if="error" class="bg-danger-50 border border-danger-500/40 text-danger-500 rounded-md p-3 text-sm mb-4">
      {{ error }}
      <div v-if="errorCode.startsWith('nonprofit_dppo') && auth.canRead('accounting')" class="mt-2">
        <RouterLink v-if="errorCode === 'nonprofit_dppo_sources_incomplete' && nonprofitPeriodId" :to="{ name: 'accounting-nonprofit-tax', params: { id: String(nonprofitPeriodId) }, query: { findings: '1' } }" :target="nonprofitLinkTarget" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-testid="nonprofit-findings-link">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.search" /></svg>
          {{ t('accounting.closing.income_tax.nonprofit_sources_fix') }}
        </RouterLink>
        <RouterLink v-else :to="{ name: 'accounting-nonprofit-dppo', query: nonprofitPeriodId ? { period: String(nonprofitPeriodId) } : { year: String(year) } }" :target="nonprofitLinkTarget" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-testid="nonprofit-dppo-link">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
          {{ t('taxReturn.open_nonprofit_dppo') }}
        </RouterLink>
      </div>
      <div v-else-if="decisionPeriodId !== null" class="mt-2">
        <RouterLink :to="resultDecisionLink(decisionPeriodId)" :target="nonprofitLinkTarget" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-testid="result-decision-link">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
          {{ t('taxReturn.open_result_decision') }}
        </RouterLink>
      </div>
    </div>

    <template v-if="state && !loading">
      <!-- Taby -->
      <div class="flex gap-1 border-b border-neutral-200 overflow-x-auto overflow-y-hidden mb-4">
        <button v-for="tk in visibleTabs" :key="tk" type="button" @click="switchTab(tk)"
          class="px-4 py-2 text-sm border-b-2 -mb-px whitespace-nowrap"
          :class="activeTab === tk ? 'border-primary-600 text-primary-700 font-medium' : 'border-transparent text-neutral-500 hover:text-neutral-700'">
          {{ tabLabel(tk) }}
        </button>
      </div>

      <!-- Přiznání bez otisku: VH se od finalizace drobně změnil, daň ale ne. Jen informace. -->
      <div v-if="type === 'po' && isFinal && state.books_current === false && state.books_current_reason === 'vh_differs_tax_same'"
        class="bg-primary-50 dark:bg-primary-500/[0.06] border border-primary-200 rounded-md p-3 text-sm text-primary-800 dark:text-primary-200 mb-4" data-test="books-vh-differs">
        {{ t('taxReturn.books_vh_differs_tax_same', { difference: formatMoney(state.books_vh?.difference ?? 0, 'CZK') }) }}
      </div>
      <div v-else-if="type === 'po' && isFinal && state.books_current === false"
        class="bg-warning-50 border border-warning-500/40 rounded-md p-3 text-sm text-warning-700 mb-4" data-test="books-changed">
        {{ t('taxReturn.books_changed_after_final') }}
        <template v-if="state.books_vh"> {{ t('taxReturn.books_vh_difference', { difference: formatMoney(state.books_vh.difference, 'CZK') }) }}</template>
      </div>

      <!-- Warnings (společné) -->
      <div v-if="knownChanged" role="status" class="bg-warning-50 border border-warning-500/40 rounded-md p-3 text-sm text-warning-700 mb-4" data-test="last-known-changed">
        {{ t('taxReturn.last_known_changed') }}
      </div>
      <div v-if="warnings.length" class="bg-warning-50 border border-warning-500/40 rounded-md p-3 text-sm text-warning-700 mb-4">
        <strong>{{ t('taxReturn.warnings') }}:</strong>
        <ul class="mt-1 list-disc list-inside">
          <li v-for="w in warnings" :key="w">{{ w }}</li>
        </ul>
      </div>

      <!-- ── Tab: Podklady ── -->
      <section v-show="activeTab === 'podklady'" class="space-y-4">
        <template v-if="type === 'po'">
          <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div class="bg-surface border border-neutral-200 rounded-lg p-4">
              <div class="text-xs uppercase text-neutral-500 mb-1">{{ t('taxReturn.po_vh') }}</div>
              <div class="text-lg font-bold font-mono">{{ formatMoney(Number(state.podklady.vh ?? 0), 'CZK') }}</div>
            </div>
            <div class="bg-surface border border-neutral-200 rounded-lg p-4">
              <div class="text-xs uppercase text-neutral-500 mb-1">{{ t('taxReturn.po_non_deductible') }}</div>
              <div class="text-lg font-bold font-mono">{{ formatMoney(Number(state.podklady.non_deductible_costs ?? 0), 'CZK') }}</div>
            </div>
            <div class="bg-surface border border-neutral-200 rounded-lg p-4">
              <div class="text-xs uppercase text-neutral-500 mb-1">{{ t('taxReturn.po_depreciation') }}</div>
              <div class="text-sm font-mono">
                {{ t('taxReturn.po_dep_tax') }}: {{ formatMoney(Number((state.podklady.depreciation as any)?.tax ?? 0), 'CZK') }}<br>
                {{ t('taxReturn.po_dep_acc') }}: {{ formatMoney(Number((state.podklady.depreciation as any)?.accounting ?? 0), 'CZK') }}
              </div>
            </div>
          </div>
          <div v-if="((state.podklady.disposals as any[]) || []).length" class="bg-surface border border-neutral-200 rounded-lg p-4">
            <div class="text-sm font-semibold mb-2">{{ t('taxReturn.po_disposals') }}</div>
            <table class="w-full text-sm">
              <thead><tr class="text-left text-neutral-500 text-xs">
                <th class="py-1">{{ t('taxReturn.inv') }}</th><th>{{ t('taxReturn.name') }}</th><th class="text-right">{{ t('taxReturn.book_residual') }}</th><th class="text-right">{{ t('taxReturn.tax_residual') }}</th><th>{{ t('taxReturn.deductibility') }}</th>
              </tr></thead>
              <tbody>
                <tr v-for="d in (state.podklady.disposals as any[])" :key="d.asset_id" class="border-t border-neutral-100">
                  <td class="py-1">{{ d.inventory_number }}</td><td>{{ d.name }}</td>
                  <td class="text-right font-mono whitespace-nowrap">
                    {{ d.book_residual_value != null ? formatMoney(d.book_residual_value, 'CZK') : '—' }}
                    <div v-if="d.book_residual_source" class="text-xs text-neutral-500 font-sans">{{ t(`taxReturn.residual_source.${d.book_residual_source}`) }}</div>
                  </td>
                  <td class="text-right font-mono whitespace-nowrap" :class="d.tax_residual_value == null ? 'text-warning-600' : ''">
                    {{ d.tax_residual_value != null ? formatMoney(d.tax_residual_value, 'CZK') : t('taxReturn.residual_unknown') }}
                    <div v-if="d.tax_residual_source" class="text-xs text-neutral-500 font-sans">{{ t(`taxReturn.residual_source.${d.tax_residual_source}`) }}</div>
                  </td>
                  <td>{{ d.deductibility }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <div v-if="((state.podklady.securities_sale as any)?.accounts || []).length" class="bg-surface border border-neutral-200 rounded-lg p-4">
            <div class="text-sm font-semibold mb-2">{{ t('taxReturn.po_securities_title') }}</div>
            <table class="w-full text-sm">
              <tbody>
                <tr><td class="py-1">{{ t('taxReturn.po_securities_shares') }}</td><td class="text-right font-mono whitespace-nowrap">{{ formatMoney(Number((state.podklady.securities_sale as any).shares_cost ?? 0), 'CZK') }}</td></tr>
                <tr class="border-t border-neutral-100"><td class="py-1">{{ t('taxReturn.po_securities_other') }}</td><td class="text-right font-mono whitespace-nowrap">{{ formatMoney(Number((state.podklady.securities_sale as any).other_cost ?? 0), 'CZK') }}</td></tr>
                <tr class="border-t border-neutral-100"><td class="py-1">{{ t('taxReturn.po_securities_income') }}</td><td class="text-right font-mono whitespace-nowrap">{{ formatMoney(Number((state.podklady.securities_sale as any).income ?? 0), 'CZK') }}</td></tr>
                <tr class="border-t border-neutral-100 font-semibold"><td class="py-1">{{ t('taxReturn.po_securities_addback') }}</td><td class="text-right font-mono whitespace-nowrap">{{ formatMoney(Number((state.podklady.securities_sale as any).addback ?? 0), 'CZK') }}</td></tr>
                <tr v-if="Number((state.podklady.securities_sale as any).review_amount ?? 0) > 0" class="border-t border-neutral-100 text-warning-700"><td class="py-1">{{ t('taxReturn.po_securities_review') }}</td><td class="text-right font-mono whitespace-nowrap">{{ formatMoney(Number((state.podklady.securities_sale as any).review_amount), 'CZK') }}</td></tr>
              </tbody>
            </table>
            <p class="text-xs text-neutral-500 mt-2">{{ t('taxReturn.po_securities_note') }}</p>
          </div>
        </template>
        <template v-else>
          <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div class="bg-surface border border-neutral-200 rounded-lg p-4">
              <div class="text-xs uppercase text-neutral-500 mb-1">{{ t('taxReturn.fo_s7_income') }}</div>
              <div class="text-lg font-bold font-mono">{{ formatMoney(Number(state.podklady.s7_income ?? 0), 'CZK') }}</div>
            </div>
            <div class="bg-surface border border-neutral-200 rounded-lg p-4">
              <div class="text-xs uppercase text-neutral-500 mb-1">{{ t('taxReturn.fo_s7_expenses') }} ({{ state.podklady.expense_mode === 'pausal' ? t('taxReturn.pausal') + ' ' + state.podklady.expense_rate + '%' : t('taxReturn.actual') }})</div>
              <div class="text-lg font-bold font-mono">{{ formatMoney(Number(state.podklady.s7_expenses ?? 0), 'CZK') }}</div>
            </div>
            <div class="bg-surface border border-neutral-200 rounded-lg p-4">
              <div class="text-xs uppercase text-neutral-500 mb-1">{{ t('taxReturn.fo_s7_base') }}</div>
              <div class="text-lg font-bold font-mono">{{ formatMoney(Number(state.podklady.s7_base ?? 0), 'CZK') }}</div>
            </div>
          </div>
          <p class="text-xs text-neutral-500">
            <router-link to="/tax" class="text-primary-600 hover:underline">{{ t('taxReturn.fo_optimizer_link') }}</router-link>
          </p>
        </template>
      </section>

      <!-- ── Tab: Úpravy a odpočty ── -->
      <section ref="editSection" v-show="activeTab === 'upravy'" class="space-y-4">
        <div v-if="isFinal" class="text-sm text-neutral-500">{{ t('taxReturn.locked_hint') }}</div>
        <section v-if="type === 'po' && state" class="bg-surface border border-neutral-200 rounded-lg p-4 space-y-3" data-testid="dppo-statement-pdf">
          <h3 class="text-sm font-semibold">{{ t('taxReturn.pdf_title') }}</h3>
          <div class="text-sm">
            <strong>{{ t(statementPdf ? 'taxReturn.pdf_custom' : 'taxReturn.pdf_auto') }}</strong>
            <span v-if="statementPdf" class="ml-2 text-neutral-500">
              {{ t('taxReturn.pdf_info', { pages: statementPdf.pages, size: Math.ceil(statementPdf.bytes / 1024) }) }}
            </span>
            <p class="mt-1 text-xs text-neutral-500">{{ t(statementPdf ? 'taxReturn.pdf_custom_hint' : 'taxReturn.pdf_auto_hint') }}</p>
          </div>
          <div class="flex flex-wrap gap-2">
            <button type="button" v-if="statementPdf && auth.canRead('reports.export')" :class="btnOutline('primary')" @click="downloadPdfAttachment">{{ t('taxReturn.pdf_download') }}</button>
            <template v-if="!isFinal && auth.canWrite('reports')">
              <input ref="pdfInput" type="file" accept=".pdf,application/pdf" class="hidden" @change="choosePdf" />
              <button type="button" :disabled="saving || loading" :class="btnOutline('primary')" @click="pdfInput?.click()">{{ t(statementPdf ? 'taxReturn.pdf_replace' : 'taxReturn.pdf_upload') }}</button>
              <button type="button" v-if="statementPdf" :disabled="saving || loading" :class="btnOutline('neutral')" @click="changePdf(null)">{{ t('taxReturn.pdf_remove') }}</button>
            </template>
          </div>
          <p v-if="!isFinal" class="text-xs text-neutral-500">{{ t('taxReturn.pdf_limit') }}</p>
        </section>
        <!-- Mimo fieldset: u finalizovaného přiznání by zakázal i nové načtení. -->
        <EmptyState v-if="closingError" variant="failed" boxed dense :title="t('taxReturn.closing_load_failed')" :message="closingError"
          data-test="tax-closing-failed" @action="retryClosing" />
        <fieldset :disabled="isFinal" class="min-w-0 space-y-4">
          <!-- Evidence daňových ztrát §34 (FO i PO) -->
          <TaxLossLedger :card="taxLosses" :type="type" :year="year" :disabled="isFinal" :period-start="periodBound('starts_on')"
            @apply-suggestion="applyLossSuggestion" @saved="reloadAfterAction()" />
          <template v-if="type === 'po'">
            <div class="bg-surface border border-neutral-200 rounded-lg p-4 space-y-3">
              <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                <label class="text-sm md:col-span-2" data-testid="return-type">{{ t('taxReturn.return_type') }}
                  <select v-model="inputs.return_type" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md">
                    <option :value="null">{{ inputs.return_type ? t('taxReturn.return_type_auto') : t('taxReturn.return_type_auto_resolved', { code: resolvedReturnType }) }}</option>
                    <option v-for="code in ['A', 'M', 'L', 'B', 'C']" :key="code" :value="code">{{ code }} - {{ t(`taxReturn.return_type_${code}`) }}</option>
                  </select>
                  <span class="block text-[11px] text-neutral-400 mt-0.5">{{ t('taxReturn.return_type_hint') }}</span></label>
                <label class="text-sm">{{ t('taxReturn.loss_carryforward') }}
                  <TaxAmountInput v-model="inputs.loss_carryforward" :error="fieldError('loss_carryforward')" @unreadable="markUnreadable('loss_carryforward', $event)" /></label>
                <!-- § 34 odst. 3: o.p.s. ztrátu neodečítá, kromě vysoké školy a poskytovatele zdravotních služeb. -->
                <label v-if="state?.podklady?.legal_form === '141'" class="text-sm" data-testid="loss-exception-34-3">{{ t('taxReturn.loss_exception_34_3') }}
                  <select v-model="inputs.loss_exception_34_3" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md">
                    <option :value="null">{{ t('taxReturn.loss_exception_34_3_none') }}</option>
                    <option value="university">{{ t('taxReturn.loss_exception_34_3_university') }}</option>
                    <option value="health_care">{{ t('taxReturn.loss_exception_34_3_health_care') }}</option>
                  </select>
                  <span class="block text-[11px] text-neutral-400 mt-0.5">{{ t('taxReturn.loss_exception_34_3_hint') }}</span></label>
                <label class="text-sm">{{ t('taxReturn.donations') }}
                  <TaxAmountInput v-model="inputs.donations" :error="fieldError('donations')" @unreadable="markUnreadable('donations', $event)" :disabled="(inputs.donation_items || []).length > 0 && !fieldError('donations')" />
                  <span class="block text-[11px] text-neutral-400 mt-0.5">{{ t('taxReturn.donations_hint_po') }}</span></label>
                <label class="text-sm">{{ t('taxReturn.rnd_deduction') }}
                  <TaxAmountInput v-model="inputs.rnd_deduction" :error="fieldError('rnd_deduction')" @unreadable="markUnreadable('rnd_deduction', $event)" />
                  <span class="block text-[11px] text-neutral-400 mt-0.5">{{ t('taxReturn.rnd_deduction_hint') }}</span></label>
                <label class="text-sm">{{ t('taxReturn.education_deduction') }}
                  <TaxAmountInput v-model="inputs.education_deduction" :error="fieldError('education_deduction')" @unreadable="markUnreadable('education_deduction', $event)" />
                  <span class="block text-[11px] text-neutral-400 mt-0.5">{{ t('taxReturn.education_deduction_hint') }}</span></label>
                <label class="text-sm">{{ t('taxReturn.disabled_avg') }}
                  <TaxAmountInput step="0.01" v-model="inputs.disabled_employees_avg" :error="fieldError('disabled_employees_avg')" @unreadable="markUnreadable('disabled_employees_avg', $event)" />
                  <span class="block text-[11px] text-neutral-400 mt-0.5">{{ t('taxReturn.disabled_avg_hint') }}</span></label>
                <label class="text-sm">{{ t('taxReturn.disabled_severe_avg') }}
                  <TaxAmountInput step="0.01" v-model="inputs.disabled_employees_severe_avg" :error="fieldError('disabled_employees_severe_avg')" @unreadable="markUnreadable('disabled_employees_severe_avg', $event)" /></label>
                <label class="text-sm">{{ t('taxReturn.stopped_execution_credit') }}
                  <TaxAmountInput v-model="inputs.stopped_execution_credit" :error="fieldError('stopped_execution_credit')" @unreadable="markUnreadable('stopped_execution_credit', $event)" />
                  <span class="block text-[11px] text-neutral-400 mt-0.5">{{ t('taxReturn.stopped_execution_credit_hint') }}</span></label>
                <label v-if="computed_?.summary?.partnership === 'ks'" class="text-sm">{{ t('taxReturn.general_partner_share_pct') }}
                  <TaxAmountInput min="0" max="100" step="0.01" v-model="inputs.general_partner_share_pct" :error="fieldError('general_partner_share_pct')"
                    @unreadable="markUnreadable('general_partner_share_pct', $event)" :placeholder="'50'" data-test="general-partner-share" />
                  <span class="block text-[11px] text-neutral-400 mt-0.5">{{ t('taxReturn.general_partner_share_pct_hint') }}</span></label>
                <label class="text-sm">{{ t('taxReturn.tax_paid_advances') }}
                  <TaxAmountInput v-model="inputs.tax_paid_advances" :error="fieldError('tax_paid_advances')" @unreadable="markUnreadable('tax_paid_advances', $event)" /></label>
                <label class="text-sm">{{ t('taxReturn.filing_deadline') }}
                  <TaxDateInput v-model="inputs.filing_deadline" :unreadable="unreadableDates" data-testid="filing-deadline" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md" />
                  <span class="block text-[11px] text-neutral-400 mt-0.5">{{ t('taxReturn.filing_deadline_hint') }}</span></label>
                <label class="text-sm">{{ t('taxReturn.bank_account') }}
                  <select v-model.number="inputs.bank_account_id" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md bg-surface">
                    <option :value="null">
                      {{ effectiveBankAccount ? t('taxReturn.bank_account_auto', { account: bankAccountLabel(effectiveBankAccount) }) : t('taxReturn.bank_account_auto_none') }}
                    </option>
                    <option v-for="acc in bankAccountOptions" :key="acc.id" :value="acc.id">{{ bankAccountLabel(acc) }}</option>
                  </select>
                  <span class="block text-[11px] text-neutral-400 mt-0.5">{{ t('taxReturn.bank_account_hint') }}</span></label>
              </div>
              <details v-if="computed_?.summary?.partnership === 'ks' && (periodBound('starts_on') || year + '-01-01') >= '2026-01-01'"
                class="mt-4 rounded-lg border border-neutral-200 p-3">
                <summary class="cursor-pointer text-sm font-medium">{{ t('taxReturn.partnership_appendix') }}</summary>
                <p class="mt-2 text-xs text-neutral-500">{{ t('taxReturn.partnership_appendix_hint') }}</p>
                <div class="mt-3 grid gap-2 sm:grid-cols-3">
                  <label v-for="field in ['partner_education', 'partner_rnd', 'partner_credits']" :key="field" class="text-sm">
                    {{ t('taxReturn.' + field) }}
                    <TaxAmountInput v-model="inputs[field]" min="0" max="99999999999999" step="1" :error="fieldError(field)" @unreadable="markUnreadable(field, $event)" />
                  </label>
                </div>
              </details>
              <DppoDeductions v-model:rnd="inputs.rnd_periods" v-model:education="inputs.education_periods" v-model:group="inputs.rnd_group"
                :rnd-amount="Number(inputs.rnd_deduction)" :education-amount="Number(inputs.education_deduction)" :lines="computed_?.lines" :unreadable-dates="unreadableDates"
                :start="periodBound('starts_on') || year + '-01-01'" :end="periodBound('ends_on') || year + '-12-31'"
                @apply="(kind, value) => inputs[kind + '_deduction'] = value" />
              <label v-if="state?.podklady.accounting_decree !== '504'" class="flex items-start gap-2 text-sm mt-3 cursor-pointer">
                <input type="checkbox" v-model="inputs.puz_to_registry" class="mt-0.5" />
                <span>{{ t('taxReturn.puz_to_registry') }}
                  <span class="block text-[11px] text-neutral-400">{{ t('taxReturn.puz_to_registry_hint') }}</span></span>
              </label>
            </div>
            <div class="bg-surface border border-neutral-200 rounded-lg p-4">
              <div class="flex items-center justify-between mb-2">
                <span class="text-sm font-semibold">{{ t('taxReturn.donation_items') }}</span>
                <button type="button" @click="addItem('donation_items')" class="text-xs text-primary-600">+ {{ t('taxReturn.add_item') }}</button>
              </div>
              <p class="text-[11px] text-neutral-400 mb-2">{{ t('taxReturn.donation_items_hint') }}</p>
              <div v-for="(it, i) in inputs.donation_items" :key="itemKey(it)" class="flex flex-wrap gap-2 mb-2">
                <input v-model="it.text" maxlength="255" :placeholder="t('taxReturn.item_text')" class="flex-1 h-9 px-2 border border-neutral-300 rounded-md text-sm" />
                <input type="number" v-model.number="it.amount" @input="trackReadable(it, $event)" @change.capture="keepUnreadable" class="w-40 h-9 px-2 border rounded-md text-sm" :class="itemError('donation_items', it) ? 'border-danger-500' : 'border-neutral-300'"
                  :aria-label="t('taxReturn.item_amount')" :aria-invalid="!!itemError('donation_items', it)" :aria-describedby="itemError('donation_items', it) ? `${itemErrorId}-donation_items-${i}` : undefined" />
                <button type="button" @click="removeItem('donation_items', i)" class="text-danger-500 text-sm px-2">×</button>
                <p v-if="itemError('donation_items', it)" :id="`${itemErrorId}-donation_items-${i}`" class="basis-full text-xs text-danger-500" data-testid="item-error">{{ itemError('donation_items', it) }}</p>
              </div>
              <p v-if="listError('donation_items')" class="text-xs text-danger-500" data-testid="items-limit-error">{{ listError('donation_items') }}</p>
            </div>
            <div class="bg-surface border border-neutral-200 rounded-lg p-4">
              <div class="flex items-center justify-between mb-2">
                <span class="text-sm font-semibold">{{ t('taxReturn.manual_increase') }}</span>
                <button type="button" @click="addItem('manual_increase_items')" class="text-xs text-primary-600">+ {{ t('taxReturn.add_item') }}</button>
              </div>
              <div v-if="filedSource" class="flex flex-wrap items-center justify-between gap-2 mb-2">
                <p class="text-[11px] text-neutral-500">{{ t('taxReturn.filed_import_source', { forma: filedSource.forma ?? '?', date: filedSource.imported_at ? formatDate(filedSource.imported_at.slice(0, 10)) : '?' }) }}</p>
                <button v-if="!isFinal && auth.canWrite('reports')" type="button" @click="cancelFiledImport(state!.return)" :class="btnOutline('warning')" data-testid="filed-import-cancel"
                  :disabled="filedImportApplying || saving || filingDirty" :title="filingDirty ? t('taxReturn.filed_import_dirty') : undefined">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
                  {{ t('taxReturn.filed_import_cancel') }}
                </button>
                <p v-if="filingDirty && !isFinal && auth.canWrite('reports')" :class="BTN_DISABLED_NOTE">{{ t('taxReturn.filed_import_dirty') }}</p>
              </div>
              <div v-for="(it, i) in inputs.manual_increase_items" :key="itemKey(it)" class="flex flex-wrap items-center gap-2 mb-2">
                <input v-model="it.text" maxlength="255" :placeholder="t('taxReturn.item_text')" class="flex-1 min-w-[12rem] h-9 px-2 border border-neutral-300 rounded-md text-sm" />
                <input type="number" v-model.number="it.amount" @input="trackReadable(it, $event)" @change.capture="keepUnreadable" class="w-40 h-9 px-2 border rounded-md text-sm" :class="itemError('manual_increase_items', it) ? 'border-danger-500' : 'border-neutral-300'"
                  :aria-label="t('taxReturn.item_amount')" :aria-invalid="!!itemError('manual_increase_items', it)" :aria-describedby="itemError('manual_increase_items', it) ? `${itemErrorId}-manual_increase_items-${i}` : undefined" />
                <select v-if="type === 'po'" v-model="it.line" :title="t('taxReturn.item_line_hint')" :aria-label="t('taxReturn.item_line')"
                  class="h-9 px-2 border border-neutral-300 rounded-md bg-surface text-xs">
                  <option :value="it.line === 62 ? 62 : undefined">{{ t('taxReturn.item_line_default', { line: 62 }) }}</option>
                  <option v-for="l in INCREASE_ITEM_LINES" :key="l" :value="l">{{ t('taxReturn.item_line_option', { line: l }) }}</option>
                </select>
                <label class="flex items-center gap-1 text-[11px] text-neutral-500 whitespace-nowrap" :title="t('taxReturn.item_flat_rate_travel_hint')">
                  <input type="checkbox" v-model="it.kind" true-value="flat_rate_travel" false-value="" />
                  {{ t('taxReturn.item_flat_rate_travel') }}
                </label>
                <button type="button" @click="removeItem('manual_increase_items', i)" class="text-danger-500 text-sm px-2">×</button>
                <p v-if="itemError('manual_increase_items', it)" :id="`${itemErrorId}-manual_increase_items-${i}`" class="basis-full text-xs text-danger-500" data-testid="item-error">{{ itemError('manual_increase_items', it) }}</p>
              </div>
              <p v-if="listError('manual_increase_items')" class="text-xs text-danger-500" data-testid="items-limit-error">{{ listError('manual_increase_items') }}</p>
            </div>
            <div class="bg-surface border border-neutral-200 rounded-lg p-4">
              <div class="flex items-center justify-between mb-2">
                <span class="text-sm font-semibold">{{ t('taxReturn.manual_decrease') }}</span>
                <button type="button" @click="addItem('manual_decrease_items')" class="text-xs text-primary-600">+ {{ t('taxReturn.add_item') }}</button>
              </div>
              <div v-for="(it, i) in inputs.manual_decrease_items" :key="itemKey(it)" class="flex flex-wrap items-center gap-2 mb-2">
                <input v-model="it.text" maxlength="255" :placeholder="t('taxReturn.item_text')" class="flex-1 min-w-[12rem] h-9 px-2 border border-neutral-300 rounded-md text-sm" />
                <input type="number" v-model.number="it.amount" @input="trackReadable(it, $event)" @change.capture="keepUnreadable" class="w-40 h-9 px-2 border rounded-md text-sm" :class="itemError('manual_decrease_items', it) ? 'border-danger-500' : 'border-neutral-300'"
                  :aria-label="t('taxReturn.item_amount')" :aria-invalid="!!itemError('manual_decrease_items', it)" :aria-describedby="itemError('manual_decrease_items', it) ? `${itemErrorId}-manual_decrease_items-${i}` : undefined" />
                <select v-if="type === 'po'" v-model="it.line" :title="t('taxReturn.item_line_hint')" :aria-label="t('taxReturn.item_line')"
                  class="h-9 px-2 border border-neutral-300 rounded-md bg-surface text-xs">
                  <option :value="it.line === 162 ? 162 : undefined">{{ t('taxReturn.item_line_default', { line: 162 }) }}</option>
                  <option v-for="l in DECREASE_ITEM_LINES" :key="l" :value="l">{{ t('taxReturn.item_line_option', { line: l }) }}</option>
                </select>
                <label class="flex items-center gap-1 text-[11px] text-neutral-500 whitespace-nowrap" :title="t('taxReturn.item_flat_rate_travel_hint')">
                  <input type="checkbox" v-model="it.kind" true-value="flat_rate_travel" false-value="" />
                  {{ t('taxReturn.item_flat_rate_travel') }}
                </label>
                <button type="button" @click="removeItem('manual_decrease_items', i)" class="text-danger-500 text-sm px-2">×</button>
                <p v-if="itemError('manual_decrease_items', it)" :id="`${itemErrorId}-manual_decrease_items-${i}`" class="basis-full text-xs text-danger-500" data-testid="item-error">{{ itemError('manual_decrease_items', it) }}</p>
              </div>
              <p v-if="listError('manual_decrease_items')" class="text-xs text-danger-500" data-testid="items-limit-error">{{ listError('manual_decrease_items') }}</p>
            </div>
            <DppoForeignIncome v-if="state?.podklady.accounting_decree !== '504' && computed_?.summary?.partnership !== 'vos'"
              v-model:exempt="inputs.foreign_exempt_items" v-model:states="inputs.foreign_tax_states"
              v-model:separate="inputs.separate_base_items" v-model:full="inputs.foreign_tax_full"
              :line130="line130" @line130="setLine130" :item-key="itemKey" :row-error="rowError" :full-error="fieldError('foreign_tax_full')"
              @unreadable="(row, field, unreadable) => markUnreadable(row ? rowKey(row, field) : field, unreadable)" />
          </template>
          <template v-else>
            <div class="bg-surface border border-neutral-200 rounded-lg p-4 grid grid-cols-1 md:grid-cols-2 gap-3">
              <label class="text-sm">{{ t('taxReturn.s6_income') }}
                <TaxAmountInput v-model="inputs.s6_employment.income" :error="fieldError('s6_employment.income')" @unreadable="markUnreadable('s6_employment.income', $event)" /></label>
              <label class="text-sm">{{ t('taxReturn.s6_withholding') }}
                <TaxAmountInput v-model="inputs.s6_employment.withholding" :error="fieldError('s6_employment.withholding')" @unreadable="markUnreadable('s6_employment.withholding', $event)" /></label>
              <label class="text-sm">{{ t('taxReturn.s8_base') }}
                <TaxAmountInput v-model="inputs.s8_capital.base" :error="fieldError('s8_capital.base')" @unreadable="markUnreadable('s8_capital.base', $event)" /></label>
              <div></div>
              <label class="text-sm">{{ t('taxReturn.s9_income') }}
                <TaxAmountInput v-model="inputs.s9_rental.income" :error="fieldError('s9_rental.income')" @unreadable="markUnreadable('s9_rental.income', $event)" /></label>
              <label class="text-sm">{{ t('taxReturn.s9_expenses') }}
                <TaxAmountInput v-model="inputs.s9_rental.expenses" :error="fieldError('s9_rental.expenses')" @unreadable="markUnreadable('s9_rental.expenses', $event)" :disabled="inputs.s9_rental.expense_mode === 'pausal' && !fieldError('s9_rental.expenses')"
                  class="disabled:bg-neutral-50 disabled:text-neutral-500" /></label>
              <label class="text-sm">{{ t('taxReturn.s9_expense_mode') }}
                <select v-model="inputs.s9_rental.expense_mode" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md">
                  <option value="actual">{{ t('taxReturn.s9_expense_mode_actual') }}</option>
                  <option value="pausal">{{ t('taxReturn.s9_expense_mode_pausal') }}</option>
                </select></label>
              <label class="text-sm">{{ t('taxReturn.s16a_separate_base') }}
                <TaxAmountInput v-model="inputs.s16a_separate_base" :error="fieldError('s16a_separate_base')" @unreadable="markUnreadable('s16a_separate_base', $event)" />
                <span class="block text-[11px] text-neutral-400 mt-0.5">{{ t('taxReturn.s16a_separate_base_hint') }}</span></label>
              <div></div>
              <label class="text-sm">{{ t('taxReturn.loss_carryforward') }}
                <TaxAmountInput v-model="inputs.loss_carryforward" :error="fieldError('loss_carryforward')" @unreadable="markUnreadable('loss_carryforward', $event)" />
                <span class="block text-[11px] text-neutral-400 mt-0.5">{{ t('taxReturn.loss_carryforward_hint_fo') }}</span></label>
              <label class="text-sm">{{ t('taxReturn.tax_paid_advances') }}
                <TaxAmountInput v-model="inputs.tax_paid_advances" :error="fieldError('tax_paid_advances')" @unreadable="markUnreadable('tax_paid_advances', $event)" /></label>
            </div>
            <div class="bg-surface border border-neutral-200 rounded-lg p-4 grid grid-cols-1 md:grid-cols-2 gap-3">
              <label class="text-sm">{{ t('taxReturn.social_paid_advances') }}
                <TaxAmountInput v-model="inputs.social_paid_advances" :error="fieldError('social_paid_advances')" @unreadable="markUnreadable('social_paid_advances', $event)" /></label>
              <label class="text-sm">{{ t('taxReturn.health_paid_advances') }}
                <TaxAmountInput v-model="inputs.health_paid_advances" :error="fieldError('health_paid_advances')" @unreadable="markUnreadable('health_paid_advances', $event)" /></label>
              <label class="text-sm">{{ t('taxReturn.payroll_gross') }}
                <TaxAmountInput v-model="inputs.s7_payroll_gross" :error="fieldError('s7_payroll_gross')" @unreadable="markUnreadable('s7_payroll_gross', $event)" :placeholder="payrollGrossSuggested !== null ? String(payrollGrossSuggested) : ''" />
                <span class="block text-[11px] text-neutral-400 mt-0.5">
                  {{ payrollGrossSuggested !== null
                    ? t('taxReturn.payroll_gross_hint_prefilled', { amount: formatMoney(payrollGrossSuggested, 'CZK') })
                    : t('taxReturn.payroll_gross_hint_empty') }}
                </span></label>
            </div>

            <div class="bg-surface border border-neutral-200 rounded-lg p-4 space-y-3">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <div><div class="text-sm font-semibold">{{ t('taxReturn.activities_title') }}</div><p class="text-xs text-neutral-500">{{ t('taxReturn.activities_hint') }}</p></div>
                <button type="button" @click="addActivity" class="h-9 px-3 rounded-md bg-primary-600 text-white text-sm whitespace-nowrap"><span aria-hidden="true">＋</span> {{ t('taxReturn.add_activity') }}</button>
              </div>
              <div v-for="(activity, index) in profile.activities" :key="index" class="border border-neutral-200 rounded-md p-3 grid grid-cols-1 md:grid-cols-4 gap-2">
                <label class="text-xs md:col-span-2">{{ t('taxReturn.activity_name') }}<input v-model="activity.name" maxlength="190" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md text-sm" /></label>
                <label class="text-xs">CZ-NACE<input v-model="activity.nace_code" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md text-sm" /><p v-if="rejectedError(`activities.${index}.nace_code`)" class="text-xs text-danger-500" data-testid="profile-error">{{ rejectedError(`activities.${index}.nace_code`) }}</p></label>
                <label class="text-xs">{{ t('taxReturn.active_months') }}<TaxAmountInput class="text-sm" v-model="activity.active_months" min="0" max="12" v-bind="profileField(`activities.${index}.active_months`, activity, 'active_months')" /></label>
                <label class="text-xs">{{ t('taxReturn.expense_mode') }}<select v-model="activity.expense_mode" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface"><option value="pausal">{{ t('taxReturn.pausal') }}</option><option value="actual">{{ t('taxReturn.actual') }}</option></select></label>
                <label v-if="activity.expense_mode === 'pausal'" class="text-xs">{{ t('taxReturn.expense_rate') }}<select v-model.number="activity.expense_rate" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface"><option v-for="rate in [30,40,60,80]" :key="rate" :value="rate">{{ rate }} %</option></select></label>
                <label class="text-xs">{{ t('taxReturn.activity_income') }}<TaxAmountInput class="text-sm" v-model="activity.income" v-bind="profileField(`activities.${index}.income`, activity, 'income')" /></label>
                <label v-if="activity.expense_mode === 'actual'" class="text-xs">{{ t('taxReturn.activity_expenses') }}<TaxAmountInput class="text-sm" v-model="activity.expenses" v-bind="profileField(`activities.${index}.expenses`, activity, 'expenses')" /></label>
                <button type="button" @click="profile.activities!.splice(index, 1)" class="self-end h-9 px-3 rounded-md border border-danger-500 text-danger-600 text-sm whitespace-nowrap"><span aria-hidden="true">×</span> {{ t('common.delete') }}</button>
              </div>
            </div>

            <div class="bg-surface border border-neutral-200 rounded-lg p-4 space-y-3">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <div><div class="text-sm font-semibold">{{ t('taxReturn.s10_items_title') }}</div>
                  <p class="text-xs text-neutral-500">{{ t('taxReturn.s10_items_hint') }}</p></div>
                <button type="button" @click="addS10Item" class="h-9 px-3 rounded-md bg-primary-600 text-white text-sm whitespace-nowrap"><span aria-hidden="true">＋</span> {{ t('taxReturn.add_item') }}</button></div>
              <div v-for="(item, index) in (inputs.s10_items || [])" :key="itemKey(item)" class="border border-neutral-200 rounded-md p-3 grid grid-cols-1 md:grid-cols-3 gap-2">
                <label class="text-xs md:col-span-2">{{ t('taxReturn.s10_kind_code') }}
                  <select v-model="item.kind_code" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface"
                    :class="item.kind_code ? '' : 'border-danger-500'">
                    <option value="">{{ t('taxReturn.s10_kind_code_empty') }}</option>
                    <option v-for="kind in section10Kinds" :key="kind.code" :value="kind.code">{{ kind.code }} - {{ kind.label }}</option>
                  </select></label>
                <label class="text-xs">{{ t('taxReturn.s10_code') }}
                  <select v-model="item.code" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface">
                    <option value="">{{ t('taxReturn.s10_code_empty') }}</option>
                    <option v-for="code in section10Codes" :key="code.code" :value="code.code">{{ code.code }} - {{ code.label }}</option>
                  </select></label>
                <label class="text-xs md:col-span-3">{{ t('taxReturn.s10_kind') }}
                  <input v-model="item.text" maxlength="255" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md text-sm" /></label>
                <label class="text-xs">{{ t('taxReturn.s10_income') }}
                  <TaxAmountInput class="text-sm" v-model="item.income" :error="rowError('s10_items', item, 'income')" @unreadable="markUnreadable(rowKey(item, 'income'), $event)" /></label>
                <label class="text-xs">{{ t('taxReturn.s10_expenses') }}
                  <TaxAmountInput class="text-sm" v-model="item.expenses" :error="rowError('s10_items', item, 'expenses')" @unreadable="markUnreadable(rowKey(item, 'expenses'), $event)" /></label>
                <button type="button" @click="inputs.s10_items.splice(index, 1)" class="self-end h-9 px-3 rounded-md border border-danger-500 text-danger-600 text-sm whitespace-nowrap"><span aria-hidden="true">×</span> {{ t('common.delete') }}</button>
              </div>
              <p v-if="tooManyS10Items()" class="text-xs text-danger-500" data-testid="items-limit-error">{{ t('taxReturn.item_error.too_many') }}</p>
            </div>

            <div class="bg-surface border border-neutral-200 rounded-lg p-4 space-y-3">
              <div class="text-sm font-semibold">{{ t('taxReturn.deductions_credits_title') }}</div>
              <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
                <label class="text-xs">{{ t('taxReturn.mortgage_interest') }}<TaxAmountInput v-model="profile.mortgage_interest" v-bind="profileField('mortgage_interest')" /></label>
                <label class="text-xs">{{ t('taxReturn.mortgage_months') }}<TaxAmountInput v-model="profile.mortgage_months" min="0" max="12" v-bind="profileField('mortgage_months')" /></label>
                <label class="text-xs" :title="t('taxReturn.pension_confirmed_hint')">{{ t('taxReturn.pension_confirmed') }}<TaxAmountInput v-model="profile.pension_contrib" v-bind="profileField('pension_contrib')" /></label>
                <label class="text-xs">{{ t('taxReturn.life_insurance') }}<TaxAmountInput v-model="profile.life_insurance" v-bind="profileField('life_insurance')" /></label>
                <label class="text-xs">DIP<TaxAmountInput v-model="profile.dip_contrib" v-bind="profileField('dip_contrib')" /></label>
                <label class="text-xs">{{ t('taxReturn.long_term_care') }}<TaxAmountInput v-model="profile.long_term_care" v-bind="profileField('long_term_care')" /></label>
                <label class="text-xs">{{ t('taxReturn.donations') }}<TaxAmountInput v-model="profile.donations" v-bind="profileField('donations')" /></label>
                <label class="text-xs">{{ t('taxReturn.disability12_months') }}<TaxAmountInput v-model="profile.disability_12_months" min="0" max="12" v-bind="profileField('disability_12_months')" /></label>
                <label class="text-xs">{{ t('taxReturn.disability3_months') }}<TaxAmountInput v-model="profile.disability_3_months" min="0" max="12" v-bind="profileField('disability_3_months')" /></label>
                <label class="text-xs">{{ t('taxReturn.ztpp_months') }}<TaxAmountInput v-model="profile.ztpp_months" min="0" max="12" v-bind="profileField('ztpp_months')" /></label>
                <template v-if="year >= 2027">
                  <label class="text-xs" :title="t('taxReturn.eet_surcharge_months_hint')">{{ t('taxReturn.eet_surcharge_months') }}<TaxAmountInput v-model="profile.eet_surcharge_months" min="0" max="12" v-bind="profileField('eet_surcharge_months')" data-test="tax-eet-surcharge-months" /></label>
                  <label class="text-xs flex items-center gap-2 md:col-span-2" :title="t('taxReturn.sales_evidence_credit_hint')"><input type="checkbox" v-model="profile.sales_evidence_credit" data-test="tax-sales-evidence-credit" /> {{ t('taxReturn.sales_evidence_credit') }}</label>
                  <label class="text-xs" :title="t('taxReturn.student_months_hint')">{{ t('taxReturn.student_months') }}<TaxAmountInput v-model="profile.student_months" min="0" max="12" v-bind="profileField('student_months')" data-test="tax-student-months" /></label>
                </template>
              </div>
            </div>

            <div class="bg-surface border border-neutral-200 rounded-lg p-4 space-y-3">
              <div class="flex flex-wrap items-center justify-between gap-2"><div class="text-sm font-semibold">{{ t('taxReturn.family_claims_title') }}</div>
                <div class="flex flex-wrap gap-2"><button type="button" @click="addChild" class="h-9 px-3 rounded-md bg-primary-600 text-white text-sm whitespace-nowrap"><span aria-hidden="true">＋</span> {{ t('taxReturn.add_child') }}</button><button v-if="auth.canWrite('reports') && hasStoredFamilyBirthNumbers" type="button" @click="toggleFamilyReveal" :disabled="familyRevealing" class="h-9 px-3 rounded-md border border-neutral-300 text-neutral-700 text-sm whitespace-nowrap" data-test="tax-family-reveal">{{ familyRevealShown ? t('taxReturn.birth_number_hide') : t('taxReturn.birth_number_reveal') }}</button><button v-if="!profile.spouse_claim" type="button" @click="enableSpouse" class="h-9 px-3 rounded-md border border-primary-600 text-primary-700 text-sm whitespace-nowrap"><span aria-hidden="true">＋</span> {{ t('taxReturn.add_spouse') }}</button></div>
              </div>
              <div v-for="(child, childIndex) in profile.children" :key="itemKey(child)" class="border border-neutral-200 rounded-md p-3 space-y-2">
                <div class="grid grid-cols-1 md:grid-cols-5 gap-2"><input v-model="child.first_name" maxlength="36" :placeholder="t('taxReturn.first_name')" class="h-9 px-2 border border-neutral-300 rounded-md text-sm" /><input v-model="child.last_name" maxlength="36" :placeholder="t('taxReturn.last_name')" class="h-9 px-2 border border-neutral-300 rounded-md text-sm" /><input v-model="child.birth_number" :placeholder="familyPlaceholder(child)" :disabled="child.birth_number_clear" autocomplete="off" data-test="tax-child-birth-number" class="h-9 px-2 border border-neutral-300 rounded-md text-sm" /><TaxDateInput v-model="child.birth_date" :unreadable="unreadableDates" data-testid="child-birth-date" class="h-9 px-2 border border-neutral-300 rounded-md text-sm" /><button type="button" @click="profile.children!.splice(childIndex, 1)" class="h-9 px-3 rounded-md border border-danger-500 text-danger-600 text-sm"><span aria-hidden="true">×</span> {{ t('common.delete') }}</button></div>
                <p v-if="rejectedError(`children.${childIndex}.birth_number`)" class="text-xs text-danger-500" data-testid="profile-error">{{ rejectedError(`children.${childIndex}.birth_number`) }}</p>
                <div v-if="child.has_birth_number" class="flex flex-wrap items-center gap-2 text-xs text-neutral-600" data-test="tax-child-birth-number-status"><span>{{ t('taxReturn.birth_number_saved') }}: <span class="font-mono">{{ familyRevealed('child', child) ?? child.birth_number_masked }}</span></span><span v-if="child.birth_number_clear" class="text-warning-700">{{ t('taxReturn.birth_number_will_remove') }}</span><span v-else class="text-neutral-500">{{ t('taxReturn.birth_number_replace_hint') }}</span><button v-if="canEditFamily" type="button" @click="toggleFamilyClear(child)" class="underline text-primary-700" data-test="tax-child-birth-number-clear">{{ child.birth_number_clear ? t('taxReturn.birth_number_keep') : t('taxReturn.birth_number_remove') }}</button></div>
                <div class="flex flex-wrap gap-4 text-xs"><label><input type="checkbox" v-model="child.shared_household_proved" /> {{ t('taxReturn.shared_household_proved') }}</label><label><input type="checkbox" v-model="child.other_parent_not_claimed_proved" /> {{ t('taxReturn.other_parent_proved') }}</label><label v-if="year >= 2027" :title="t('taxReturn.preschool_expenses_hint')">{{ t('taxReturn.preschool_expenses') }}<TaxAmountInput v-model="child.preschool_expenses" v-bind="profileField(`children.${childIndex}.preschool_expenses`, child, 'preschool_expenses')" data-test="tax-child-preschool-expenses" /></label></div>
                <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-6 gap-1"><label v-for="month in child.months" :key="month.month" class="border border-neutral-200 rounded p-1 text-[11px]"><input type="checkbox" v-model="month.claimed" /> {{ month.month }}. <select v-model.number="month.order" class="ml-1 border border-neutral-300 rounded bg-surface"><option :value="1">1.</option><option :value="2">2.</option><option :value="3">3.+</option></select><label class="ml-1"><input type="checkbox" v-model="month.ztpp" /> ZTP/P</label></label></div>
              </div>
              <div v-if="profile.spouse_claim" class="border border-neutral-200 rounded-md p-3 space-y-2">
                <div class="grid grid-cols-1 md:grid-cols-5 gap-2"><input v-model="profile.spouse_claim.first_name" maxlength="36" :placeholder="t('taxReturn.first_name')" class="h-9 px-2 border border-neutral-300 rounded-md text-sm" /><input v-model="profile.spouse_claim.last_name" maxlength="36" :placeholder="t('taxReturn.last_name')" class="h-9 px-2 border border-neutral-300 rounded-md text-sm" /><input v-model="profile.spouse_claim.birth_number" :placeholder="familyPlaceholder(profile.spouse_claim)" :disabled="profile.spouse_claim.birth_number_clear" autocomplete="off" data-test="tax-spouse-birth-number" class="h-9 px-2 border border-neutral-300 rounded-md text-sm" /><div><TaxAmountInput class="mt-0! text-sm" v-model="profile.spouse_claim.eligible_months" min="0" max="12" v-bind="profileField('spouse_claim.eligible_months')" :title="t('taxReturn.eligible_months')" /></div><button type="button" @click="profile.spouse_claim = null" class="h-9 px-3 rounded-md border border-danger-500 text-danger-600 text-sm"><span aria-hidden="true">×</span> {{ t('common.delete') }}</button></div>
                <p v-if="rejectedError('spouse_claim.birth_number')" class="text-xs text-danger-500" data-testid="profile-error">{{ rejectedError('spouse_claim.birth_number') }}</p>
                <div v-if="profile.spouse_claim.has_birth_number" class="flex flex-wrap items-center gap-2 text-xs text-neutral-600" data-test="tax-spouse-birth-number-status"><span>{{ t('taxReturn.birth_number_saved') }}: <span class="font-mono">{{ familyRevealed('spouse', profile.spouse_claim) ?? profile.spouse_claim.birth_number_masked }}</span></span><span v-if="profile.spouse_claim.birth_number_clear" class="text-warning-700">{{ t('taxReturn.birth_number_will_remove') }}</span><span v-else class="text-neutral-500">{{ t('taxReturn.birth_number_replace_hint') }}</span><button v-if="canEditFamily" type="button" @click="toggleFamilyClear(profile.spouse_claim)" class="underline text-primary-700" data-test="tax-spouse-birth-number-clear">{{ profile.spouse_claim.birth_number_clear ? t('taxReturn.birth_number_keep') : t('taxReturn.birth_number_remove') }}</button></div>
                <label class="block text-xs md:max-w-xs">{{ t('taxReturn.spouse_income') }}<TaxAmountInput v-model="profile.spouse_claim.own_income" v-bind="profileField('spouse_claim.own_income')" /></label>
                <div class="flex flex-wrap gap-4 text-xs"><label><input type="checkbox" v-model="profile.spouse_claim.income_proved" /> {{ t('taxReturn.income_proved') }}</label><label><input type="checkbox" v-model="profile.spouse_claim.shared_household_proved" /> {{ t('taxReturn.shared_household_proved') }}</label><label><input type="checkbox" v-model="profile.spouse_claim.child_under_three_proved" /> {{ t('taxReturn.child_under_three_proved') }}</label><label><input type="checkbox" v-model="profile.spouse_claim.ztpp" /> ZTP/P</label></div>
              </div>
            </div>

            <div class="bg-surface border border-neutral-200 rounded-lg p-4 space-y-3 overflow-x-auto">
              <div class="text-sm font-semibold">{{ t('taxReturn.osvc_months_title') }}</div>
              <table class="w-full min-w-[760px] text-xs"><thead><tr><th class="text-left">{{ t('taxReturn.month') }}</th><th>{{ t('taxReturn.activity_status') }}</th><th>{{ t('taxReturn.social_participates') }}</th><th>{{ t('taxReturn.health_minimum') }}</th><th>{{ t('taxReturn.state_insured') }}</th><th>{{ t('taxReturn.employed') }}</th><th>{{ t('taxReturn.new_osvc') }}</th></tr></thead><tbody><tr v-for="month in profile.osvc_months" :key="month.month" class="border-t border-neutral-100"><td>{{ month.month }}.</td><td><select v-model="month.activity_status" class="h-8 border border-neutral-300 rounded bg-surface"><option value="inactive">{{ t('taxReturn.inactive') }}</option><option value="main">{{ t('taxReturn.main') }}</option><option value="secondary">{{ t('taxReturn.secondary') }}</option></select></td><td class="text-center"><input type="checkbox" v-model="month.social_participates" /></td><td class="text-center"><input type="checkbox" v-model="month.health_minimum_applies" /></td><td class="text-center"><input type="checkbox" v-model="month.state_insured" /></td><td class="text-center"><input type="checkbox" v-model="month.employed" /></td><td class="text-center"><input type="checkbox" v-model="month.new_osvc" /></td></tr></tbody></table>
            </div>

            <div v-if="closing" class="bg-surface border border-neutral-200 rounded-lg p-4 space-y-4">
              <div class="flex flex-wrap items-center justify-between gap-2"><div><div class="text-sm font-semibold">{{ t('taxReturn.de_closing_title') }}</div><div class="text-xs text-neutral-500">{{ closing.status === 'final' ? t('taxReturn.status_final') : t('taxReturn.status_draft') }}<span v-if="closing.source_hash"> · {{ closing.source_hash.slice(0, 12) }}…</span></div></div><div class="flex flex-wrap gap-2"><button v-if="closing.status === 'draft'" type="button" @click="saveClosing" :disabled="closingBusy" class="h-9 px-3 rounded-md border border-primary-600 text-primary-700 text-sm"><span aria-hidden="true">✓</span> {{ t('taxReturn.save_closing') }}</button><button v-if="closing.status === 'draft'" type="button" @click="finalizeClosing" :disabled="closingBusy" class="h-9 px-3 rounded-md bg-success-600 text-white text-sm"><span aria-hidden="true">✓</span> {{ t('taxReturn.finalize_closing') }}</button><button v-else type="button" @click="reopenClosing" :disabled="closingBusy" class="h-9 px-3 rounded-md border border-warning-500 text-warning-700 text-sm"><span aria-hidden="true">↶</span> {{ t('taxReturn.reopen_closing') }}</button></div></div>
              <div v-if="closing.status === 'draft' && closing.journal_suggestions?.length" class="rounded-md bg-neutral-50 p-3 space-y-2 text-sm">
                <p>{{ t('taxReturn.de_journal_hint') }}</p>
                <div v-for="item in closing.journal_suggestions" :key="item.instrument + item.field" class="flex flex-wrap gap-2 items-center">
                  <span>{{ t('taxReturn.closing_balance_' + item.instrument) }} · {{ t(item.field === 'opening_balances' ? 'taxReturn.opening_balance' : 'taxReturn.closing_balance') }}</span>
                  <strong>{{ formatMoney(item.value, 'CZK') }}</strong>
                  <button type="button" class="rounded-md border border-primary-600 text-primary-700 px-2 py-1 text-xs disabled:opacity-50"
                    :disabled="closingBusy || closing[item.field][item.instrument] === item.value"
                    @click="closing[item.field][item.instrument] = item.value">{{ t('taxReturn.de_journal_apply') }}</button>
                </div>
              </div>
              <fieldset :disabled="closing.status === 'final' || closingBusy" class="min-w-0 space-y-4"><div class="grid grid-cols-1 md:grid-cols-2 gap-2"><label v-for="key in closingChecks" :key="key" class="text-xs"><input type="checkbox" v-model="closing.checklist[key]" /> {{ t('taxReturn.closing_check_' + key) }}</label></div>
                <div class="overflow-x-auto"><table class="w-full min-w-[620px] text-xs"><thead><tr><th class="text-left">{{ t('taxReturn.closing_balance_kind') }}</th><th>{{ t('taxReturn.opening_balance') }}</th><th>{{ t('taxReturn.closing_balance') }}</th></tr></thead><tbody><tr v-for="key in closingBalanceKeys" :key="key" class="border-t border-neutral-100"><td>{{ t('taxReturn.closing_balance_' + key) }}</td><td><TaxAmountInput small class="mt-0!" v-model="closing.opening_balances[key]" v-bind="closingField(`opening_balances.${key}`)" :data-testid="`closing-opening-${key}`" /></td><td><TaxAmountInput small class="mt-0!" v-model="closing.closing_balances[key]" v-bind="closingField(`closing_balances.${key}`)" :data-testid="`closing-closing-${key}`" /></td></tr></tbody></table></div>
                <div><div class="flex flex-wrap items-center justify-between gap-2 mb-2"><span class="text-sm font-medium">{{ t('taxReturn.non_cash_adjustments') }}</span><button type="button" @click="addClosingAdjustment" class="h-8 px-2 rounded-md border border-primary-600 text-primary-700 text-xs"><span aria-hidden="true">＋</span> {{ t('taxReturn.add_item') }}</button></div><div v-for="(adjustment, index) in closing.adjustments" :key="itemKey(adjustment)" class="grid grid-cols-1 md:grid-cols-6 gap-2 mb-2"><TaxDateInput v-model="adjustment.adjustment_on" :unreadable="unreadableClosingDates" data-testid="adjustment-date" class="h-9 px-2 border border-neutral-300 rounded-md text-xs" /><select v-model="adjustment.kind" class="h-9 px-2 border border-neutral-300 rounded-md text-xs bg-surface"><option v-for="kind in ['setoff','barter','in_kind_income','debt_forgiveness','private_use','shortage','damage','inventory','receivable','payable','section23_other']" :key="kind" :value="kind">{{ t('taxReturn.adjustment_' + kind) }}</option></select><select v-model="adjustment.direction" class="h-9 px-2 border border-neutral-300 rounded-md text-xs bg-surface"><option value="increase">{{ t('taxReturn.increase') }}</option><option value="decrease">{{ t('taxReturn.decrease') }}</option><option value="neutral">{{ t('taxReturn.neutral') }}</option></select><div><TaxAmountInput class="mt-0! text-xs" v-model="adjustment.amount" v-bind="closingField(`adjustments.${index}.amount`, adjustment)" data-testid="adjustment-amount" /></div><input v-model="adjustment.description" maxlength="500" :placeholder="t('taxReturn.description')" class="h-9 px-2 border border-neutral-300 rounded-md text-xs" /><button type="button" @click="closing.adjustments.splice(index, 1)" class="h-9 px-2 border border-danger-500 text-danger-600 rounded-md text-xs"><span aria-hidden="true">×</span></button><template v-for="field in ['adjustment_on', 'kind', 'direction', 'description']" :key="field"><p v-if="closingRejected(`adjustments.${index}.${field}`)" class="md:col-span-6 text-xs text-danger-500" data-testid="closing-error">{{ closingRejected(`adjustments.${index}.${field}`) }}</p></template></div></div>
              </fieldset>
            </div>
            <p class="text-xs text-neutral-500">{{ t('taxReturn.fo_deductions_hint') }}</p>
          </template>
          <div v-if="variant === 'dodatecne'" class="bg-surface border border-neutral-200 rounded-lg p-4 grid grid-cols-1 md:grid-cols-2 gap-3">
            <label class="text-sm">{{ t('taxReturn.last_known_tax') }}
              <TaxAmountInput v-model="inputs.last_known_tax" :error="fieldError('last_known_tax')" @unreadable="markUnreadable('last_known_tax', $event)" @input="delete prefilledKnown.last_known_tax" data-testid="last-known-tax" />
              <span v-if="type === 'fo'" class="block text-[11px] text-neutral-400 mt-0.5">{{ t('taxReturn.last_known_bonus_hint') }}</span></label>
            <label class="text-sm">{{ t('taxReturn.last_known_loss') }}
              <TaxAmountInput v-model="inputs.last_known_loss" :error="fieldError('last_known_loss')" @unreadable="markUnreadable('last_known_loss', $event)" @input="delete prefilledKnown.last_known_loss" data-testid="last-known-loss" />
              <span class="block text-[11px] text-neutral-400 mt-0.5">{{ t('taxReturn.last_known_loss_hint') }}</span></label>
            <label class="text-sm">{{ t('taxReturn.d_zjist') }}
              <TaxDateInput v-model="inputs.d_zjist" :unreadable="unreadableDates" data-testid="d-zjist" class="mt-1 w-full h-9 px-2 border border-neutral-300 rounded-md" /></label>
            <label class="block text-sm md:col-span-2">{{ t('taxReturn.amend_reason') }}
              <textarea v-model="inputs.amend_reason" rows="2" class="mt-1 w-full px-2 py-1 border border-neutral-300 rounded-md"></textarea><span v-if="inputRejected('amend_reason')" class="block text-xs text-danger-500" data-testid="input-error">{{ inputRejected('amend_reason') }}</span></label>
          </div>
          <div v-else-if="variant === 'opravne'" class="bg-surface border border-neutral-200 rounded-lg p-4">
            <label class="block text-sm">{{ t('taxReturn.amend_reason') }}
              <textarea v-model="inputs.amend_reason" rows="2" class="mt-1 w-full px-2 py-1 border border-neutral-300 rounded-md"></textarea><span v-if="inputRejected('amend_reason')" class="block text-xs text-danger-500" data-testid="input-error">{{ inputRejected('amend_reason') }}</span></label>
          </div>
          <label class="block text-sm">{{ t('taxReturn.notes') }}
            <textarea v-model="inputs.notes" rows="2" class="mt-1 w-full px-2 py-1 border border-neutral-300 rounded-md"></textarea><span v-if="inputRejected('notes')" class="block text-xs text-danger-500" data-testid="input-error">{{ inputRejected('notes') }}</span></label>
        </fieldset>
      </section>

      <!-- ── Tab: Náhled ── -->
      <section v-show="activeTab === 'nahled'" class="space-y-4">
        <!-- Feature 2 — auto-návrhy připočitatelných (§25) / odečitatelných (§20/§34) položek k ověření. -->
        <div v-if="hasSuggestions" class="bg-warning-50 border border-warning-500/40 rounded-lg p-4">
          <div class="text-sm font-semibold text-warning-800 mb-1">{{ t('taxReturn.suggest_title') }}</div>
          <p class="text-xs text-warning-700/90 mb-3">{{ t('taxReturn.suggest_hint') }}</p>
          <div v-if="addbackSuggestions.length" class="mb-3">
            <div class="text-xs uppercase text-neutral-500 mb-1">{{ t('taxReturn.suggest_addbacks') }}</div>
            <ul class="space-y-1.5 text-sm">
              <li v-for="a in addbackSuggestions" :key="a.account_code" class="flex justify-between gap-3">
                <span>
                  <span class="font-mono">{{ a.account_code }}</span> - {{ a.name }}
                  <span v-if="a.already_non_deductible" class="ml-1 text-[10px] px-1 py-0.5 rounded bg-success-100 text-success-800">{{ t('taxReturn.suggest_already') }}</span>
                  <span class="block text-xs text-neutral-500">{{ t(a.hint_key) }}</span>
                </span>
                <span class="font-mono whitespace-nowrap">{{ formatMoney(a.amount, 'CZK') }}</span>
              </li>
            </ul>
          </div>
          <div v-if="deductionSuggestions.length || (taxLosses.suggested ?? 0) > 0">
            <div class="text-xs uppercase text-neutral-500 mb-1">{{ t('taxReturn.suggest_deductions') }}</div>
            <ul class="space-y-1.5 text-sm">
              <li v-for="d in deductionSuggestions" :key="d.key" class="flex justify-between gap-3">
                <span>{{ t(d.hint_key) }} <span class="font-mono text-neutral-400">({{ d.account_code }})</span></span>
                <span class="font-mono whitespace-nowrap">{{ formatMoney(d.amount, 'CZK') }}</span>
              </li>
              <li v-if="(taxLosses.suggested ?? 0) > 0" class="flex justify-between gap-3">
                <span>{{ t('taxReturn.suggest_deduct_loss') }}</span>
                <span class="font-mono whitespace-nowrap">{{ formatMoney(taxLosses.suggested, 'CZK') }}</span>
              </li>
            </ul>
          </div>
        </div>

        <div class="bg-surface border border-neutral-200 rounded-lg overflow-hidden">
          <table class="w-full text-sm">
            <thead><tr class="text-left text-neutral-500 text-xs bg-neutral-50">
              <th class="px-3 py-2 w-16">{{ t('taxReturn.line') }}</th><th>{{ t('taxReturn.description') }}</th>
              <th class="px-3 text-right whitespace-nowrap">{{ t('taxReturn.value') }}</th><th class="hidden md:table-cell px-3">{{ t('taxReturn.source') }}</th>
            </tr></thead>
            <tbody>
              <tr v-for="l in (computed_?.lines ?? [])" :key="String(l.line)" class="border-t border-neutral-100">
                <td class="px-3 py-1.5 text-neutral-500 font-mono">{{ l.code }}</td>
                <td>{{ l.label }}</td>
                <td class="px-3 text-right font-mono whitespace-nowrap">{{ formatMoney(l.value, 'CZK') }}</td>
                <td class="hidden md:table-cell px-3 text-xs text-neutral-400">{{ l.source }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <p class="text-xs text-neutral-500">{{ t('taxReturn.vh_realtime_note') }}</p>

        <div v-if="computed_?.table_a?.length" class="bg-surface border border-neutral-200 rounded-lg p-4" data-testid="dppo-table-a">
          <div class="text-sm font-semibold mb-2">{{ t('taxReturn.table_a_title') }}</div>
          <div v-for="(row, index) in computed_.table_a" :key="index" class="flex justify-between gap-3 py-0.5 text-sm">
            <span>{{ row.name }}</span><span class="font-mono whitespace-nowrap">{{ formatMoney(row.amount, 'CZK') }}</span>
          </div>
        </div>

        <div v-if="computed_?.foreign_tax_credit" class="bg-surface border border-neutral-200 rounded-lg p-4 overflow-x-auto" data-testid="dppo-foreign-credit">
          <div class="text-sm font-semibold mb-2">{{ t('taxReturn.foreign.table_title') }}</div>
          <table v-if="computed_.foreign_tax_credit.states.length" class="w-full text-sm">
            <thead><tr class="text-left text-neutral-500 text-xs">
              <th class="py-1">{{ t('taxReturn.foreign.country') }}</th>
              <th class="px-3 text-right">{{ t('taxReturn.foreign.net') }}</th>
              <th class="px-3 text-right">{{ t('taxReturn.foreign.credit_tax') }}</th>
              <th class="text-right">{{ t('taxReturn.foreign.credited') }}</th>
            </tr></thead>
            <tbody>
              <tr v-for="row in computed_.foreign_tax_credit.states" :key="row.country" class="border-t border-neutral-100">
                <td class="py-1">{{ row.country }}</td>
                <td class="px-3 text-right font-mono whitespace-nowrap">{{ formatMoney(row.net, 'CZK') }}</td>
                <td class="px-3 text-right font-mono whitespace-nowrap">{{ formatMoney(row.tax, 'CZK') }}</td>
                <td class="text-right font-mono whitespace-nowrap">{{ formatMoney(row.credit ?? 0, 'CZK') }}</td>
              </tr>
            </tbody>
          </table>
          <p v-if="computed_.foreign_tax_credit.full" class="mt-2 text-sm">{{ t('taxReturn.foreign.full') }}: <span class="font-mono">{{ formatMoney(computed_.foreign_tax_credit.full, 'CZK') }}</span></p>
          <p v-if="computed_.foreign_tax_credit.unused" class="mt-2 text-xs text-neutral-500">{{ t('taxReturn.foreign.unused', { amount: formatMoney(computed_.foreign_tax_credit.unused, 'CZK') }) }}</p>
        </div>

        <div v-if="type === 'po' && !isFinal && projectionWarnings.length" class="bg-warning-50 border border-warning-500/40 rounded-md p-3 text-sm text-warning-700" data-test="projection-warnings">
          <strong>{{ t('taxReturn.projection_incomplete') }}</strong>
          <ul class="mt-1 list-disc list-inside">
            <li v-for="w in projectionWarnings" :key="w.source">{{ projectionWarningLabel(w) }}: {{ w.reason }}</li>
          </ul>
        </div>

        <!-- Feature 1 — projekce dosud NEzaúčtovaných závěrkových operací do VH (posted → projektovaný). -->
        <div v-if="projection?.is_projection" class="bg-surface border border-primary-500/40 rounded-lg p-4">
          <div class="text-sm font-semibold mb-1">{{ t('taxReturn.projection_title') }}</div>
          <p class="text-xs text-neutral-500 mb-3">{{ t('taxReturn.projection_note') }}</p>
          <div class="space-y-1 text-sm max-w-md">
            <div class="flex justify-between">
              <span>{{ t('taxReturn.projection_vh_posted') }}</span>
              <span class="font-mono">{{ formatMoney(projection.vh_posted, 'CZK') }}</span>
            </div>
            <div v-for="it in projection.items" :key="it.key" class="flex justify-between"
              :class="it.optional ? 'text-neutral-400' : 'text-neutral-700'">
              <span>
                {{ it.sign >= 0 ? '+' : '−' }} {{ t(closingProjectionLabelKey(it)) }}
                <span v-if="it.optional" class="text-[10px] uppercase ml-1">· {{ t('taxReturn.projection_optional') }}</span>
                <RouterLink v-if="closingProjectionSource(it.key, projectionPeriodId)" :to="closingProjectionSource(it.key, projectionPeriodId)!.to"
                  class="text-xs text-primary-600 hover:underline ml-1">({{ t(closingProjectionSource(it.key, projectionPeriodId)!.labelKey) }})</RouterLink>
              </span>
              <span class="font-mono whitespace-nowrap">{{ it.sign >= 0 ? '+' : '−' }}{{ formatMoney(it.amount, 'CZK') }}</span>
            </div>
            <div class="flex justify-between border-t border-neutral-200 pt-1 font-semibold">
              <span>{{ t('taxReturn.projection_vh_projected') }}</span>
              <span class="font-mono">{{ formatMoney(projection.vh_projected, 'CZK') }}</span>
            </div>
            <div class="flex justify-between">
              <span>{{ t('taxReturn.projection_tax') }}</span>
              <span class="font-mono">{{ formatMoney(projection.projected_tax, 'CZK') }}</span>
            </div>
          </div>
        </div>

        <div class="flex flex-wrap gap-4">
          <div class="bg-surface border border-neutral-200 rounded-lg p-4 flex-1 min-w-[180px]">
            <div class="text-xs uppercase text-neutral-500">{{ t('taxReturn.total_tax') }}</div>
            <div class="text-2xl font-bold font-mono">{{ formatMoney(Number(computed_?.tax ?? 0), 'CZK') }}</div>
            <div v-if="projection?.is_projection" class="text-xs text-primary-600 mt-1">
              {{ t('taxReturn.projection_after_close') }}: <span class="font-mono font-semibold">{{ formatMoney(projection.projected_tax, 'CZK') }}</span>
            </div>
          </div>
          <div class="bg-surface border border-neutral-200 rounded-lg p-4 flex-1 min-w-[180px]">
            <div class="text-xs uppercase text-neutral-500">{{ t('taxReturn.balance_due') }}</div>
            <div class="text-2xl font-bold font-mono" :class="Number(computed_?.balance_due ?? 0) >= 0 ? 'text-danger-500' : 'text-success-600'">
              {{ formatMoney(Math.abs(Number(computed_?.balance_due ?? 0)), 'CZK') }}
            </div>
            <div class="text-xs text-neutral-500">{{ Number(computed_?.balance_due ?? 0) >= 0 ? t('taxReturn.to_pay') : t('taxReturn.overpaid') }}</div>
          </div>
          <div v-if="computed_?.next_advances && computed_.next_advances.regime !== 'none'" class="bg-surface border border-neutral-200 rounded-lg p-4 flex-1 min-w-[180px]">
            <div class="text-xs uppercase text-neutral-500">{{ t('taxReturn.next_advances') }}</div>
            <div class="text-lg font-bold font-mono">{{ computed_.next_advances.count }}× {{ formatMoney(computed_.next_advances.amount, 'CZK') }}</div>
            <div class="text-xs text-neutral-500">{{ computed_.next_advances.note }}</div>
          </div>
        </div>
        <div v-if="computed_?.amendment" class="bg-surface border border-neutral-200 rounded-lg p-4">
          <div class="text-sm font-semibold mb-2">{{ t('taxReturn.amendment_title') }}</div>
          <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-sm">
            <div>
              <div class="text-xs uppercase text-neutral-500">{{ t('taxReturn.amendment_new_tax') }}</div>
              <div class="font-mono font-semibold">{{ formatMoney(computed_.amendment.new_tax, 'CZK') }}</div>
            </div>
            <div>
              <div class="text-xs uppercase text-neutral-500">{{ t('taxReturn.amendment_last_known_tax') }}</div>
              <div class="font-mono font-semibold">{{ formatMoney(computed_.amendment.last_known_tax, 'CZK') }}</div>
            </div>
            <div>
              <div class="text-xs uppercase text-neutral-500">{{ t('taxReturn.amendment_difference') }}</div>
              <div class="font-mono font-semibold" :class="computed_.amendment.tax_difference < 0 ? 'text-danger-500' : 'text-success-600'">
                {{ computed_.amendment.tax_difference >= 0 ? '+' : '' }}{{ formatMoney(computed_.amendment.tax_difference, 'CZK') }}
              </div>
            </div>
            <template v-if="computed_.amendment.new_loss || computed_.amendment.last_known_loss">
              <div>
                <div class="text-xs uppercase text-neutral-500">{{ t('taxReturn.amendment_new_loss') }}</div>
                <div class="font-mono font-semibold">{{ formatMoney(computed_.amendment.new_loss ?? 0, 'CZK') }}</div>
              </div>
              <div>
                <div class="text-xs uppercase text-neutral-500">{{ t('taxReturn.last_known_loss') }}</div>
                <div class="font-mono font-semibold">{{ formatMoney(computed_.amendment.last_known_loss ?? 0, 'CZK') }}</div>
              </div>
              <div>
                <div class="text-xs uppercase text-neutral-500">{{ t('taxReturn.amendment_difference') }}</div>
                <div class="font-mono font-semibold">{{ (computed_.amendment.loss_difference ?? 0) >= 0 ? '+' : '' }}{{ formatMoney(computed_.amendment.loss_difference ?? 0, 'CZK') }}</div>
              </div>
            </template>
          </div>
        </div>
      </section>

      <!-- ── Tab: Export ── -->
      <section v-show="activeTab === 'export'" class="space-y-4">
        <div class="bg-surface border border-neutral-200 rounded-lg p-5">
          <h3 class="text-sm font-semibold mb-1">{{ t('taxReturn.export_xml_title') }}</h3>
          <p class="text-xs text-neutral-500 mb-3">{{ t('taxReturn.export_xml_hint') }}</p>
          <button type="button" @click="downloadXml" class="inline-flex items-center gap-2 h-9 px-4 rounded-md bg-primary-600 text-white text-sm">
            {{ t('taxReturn.download_xml') }}
          </button>
        </div>

        <div v-if="auth.canRead('reports.export')" class="bg-surface border border-neutral-200 rounded-lg p-5" data-testid="export-pdf-box">
          <h3 class="text-sm font-semibold mb-1">{{ t('taxReturn.export_pdf_title') }}</h3>
          <p class="text-xs text-neutral-500 mb-3">{{ t('taxReturn.export_pdf_hint') }}</p>
          <div class="flex flex-wrap items-center gap-2">
            <button type="button" @click="downloadReportPdf" :class="[btnOutline('neutral'), 'whitespace-nowrap']" data-testid="export-pdf-download">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.download" /></svg>
              {{ t('taxReturn.export_pdf_download') }}
            </button>
          </div>
        </div>

        <!-- Featura A — rekonciliace proti PODANÉMU přiznání (jen DPPO) -->
        <div v-if="type === 'po'" ref="filedImportBox" class="bg-surface border border-neutral-200 rounded-lg p-5" data-testid="filed-return-box">
          <h3 class="text-sm font-semibold mb-1">{{ t('taxReturn.reconcile_title') }}</h3>
          <p class="text-xs text-neutral-500 mb-3">{{ t('taxReturn.reconcile_hint') }}</p>
          <div class="flex items-center gap-2 flex-wrap">
            <input type="file" accept=".xml,text/xml,application/xml" data-testid="reconcile-file" @change="onReconcileFileChange" :disabled="filedImportApplying"
              class="text-sm file:mr-3 file:h-8 file:px-3 file:rounded-md file:border-0 file:bg-neutral-100 file:text-neutral-700 dark:file:bg-neutral-800 dark:file:text-neutral-200" />
            <button type="button" @click="runReconcile" data-testid="reconcile-run" :disabled="!reconcileFile || reconcileLoading"
              class="inline-flex items-center gap-2 h-9 px-4 rounded-md bg-primary-600 text-white text-sm disabled:opacity-50">
              {{ reconcileLoading ? t('taxReturn.reconcile_running') : t('taxReturn.reconcile_run') }}
            </button>
            <button type="button" @click="previewFiledImport" :disabled="!reconcileFile || filedImportLoading" :class="btnOutline('primary')" data-testid="filed-import-preview">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eye" /></svg>
              {{ filedImportLoading ? t('taxReturn.filed_import_running') : t('taxReturn.filed_import_preview') }}
            </button>
          </div>
          <div v-if="reconcileError" class="bg-danger-50 border border-danger-500/40 text-danger-500 rounded-md p-3 text-sm mt-3">{{ reconcileError }}</div>

          <div v-if="filedImport" class="mt-4 border border-neutral-200 dark:border-neutral-700 rounded-lg p-4" data-testid="filed-import">
            <h4 class="text-sm font-semibold mb-1">{{ t('taxReturn.filed_import_title') }}</h4>
            <p class="text-xs text-neutral-500 mb-3">{{ t('taxReturn.filed_import_hint') }}</p>
            <div class="bg-neutral-50 dark:bg-neutral-800/60 border border-neutral-200 dark:border-neutral-700 rounded-md p-3 text-sm font-medium flex flex-wrap gap-x-4 gap-y-1">
              <span>{{ t('taxReturn.reconcile_filing_info', {
                forma: filedImport.filing.dapdpp_forma, verze: filedImport.filing.verze_pis,
                od: filedImport.filing.zdobd_od || '?', do: filedImport.filing.zdobd_do || '?' }) }}</span>
              <span>{{ t('taxReturn.filed_import_losses', {
                year_loss: formatMoney(filedImport.losses.year_loss, 'CZK'), applied: formatMoney(filedImport.losses.applied, 'CZK') }) }}</span>
            </div>
            <div v-if="filedImportMsg" class="bg-success-50 border border-success-500/40 text-success-800 rounded-md p-3 text-sm mt-3">{{ filedImportMsg }}</div>
            <div v-if="filedImport.blocked" class="bg-danger-50 border border-danger-500/40 text-danger-500 rounded-md p-3 text-sm mt-3">{{ filedImport.blocked }}</div>
            <div v-else-if="filedImport.current.exists && !filedImport.status" class="bg-warning-50 border border-warning-500/40 text-warning-700 rounded-md p-3 text-sm mt-3">{{ t('taxReturn.filed_import_existing') }}</div>
            <ul v-if="filedImport.notices.length" class="bg-warning-50 border border-warning-500/40 rounded-md p-3 text-sm text-warning-700 mt-3 list-disc list-inside">
              <li v-for="n in filedImport.notices" :key="n">{{ n }}</li>
            </ul>
            <div v-if="filedImport.conflicts?.length" class="mt-3 flex flex-wrap items-center gap-2" data-testid="filed-import-conflicts">
              <template v-for="c in filedImport.conflicts" :key="`${c.year}-${c.variant}-${c.variant_seq}`">
                <button v-if="c.filed && c.status === 'draft' && auth.canWrite('reports')" type="button" @click="cancelFiledImport(c)" :class="btnOutline('warning')"
                  :disabled="filedImportApplying || filedImportLoading || saving || filingDirty" :title="filingDirty ? t('taxReturn.filed_import_dirty') : undefined">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
                  {{ t('taxReturn.filed_import_cancel_year', { year: fiscalPeriodLabel(c.year), variant: t('taxReturn.variant_' + c.variant) }) }}
                </button>
                <button type="button" @click="openConflict(c)" :class="btnOutline('neutral')">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eye" /></svg>
                  {{ t('taxReturn.filed_import_open_year', { year: fiscalPeriodLabel(c.year), variant: t('taxReturn.variant_' + c.variant) }) }}
                </button>
              </template>
            </div>

            <div class="mt-3 grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
              <div v-for="key in (['manual_increase_items', 'manual_decrease_items'] as const)" :key="key">
                <div class="text-xs font-semibold text-neutral-600 mb-1">{{ t(key === 'manual_increase_items' ? 'taxReturn.filed_import_items_increase' : 'taxReturn.filed_import_items_decrease') }}</div>
                <ul class="space-y-0.5">
                  <li v-for="(it, i) in proposedItems(key)" :key="key + i" class="flex justify-between gap-3">
                    <span><span v-if="it.line" class="font-mono text-neutral-400 mr-1">{{ t('taxReturn.item_line_option', { line: it.line }) }}</span>{{ it.text }}</span>
                    <span class="font-mono whitespace-nowrap">{{ formatMoney(it.amount, 'CZK') }}</span>
                  </li>
                  <li v-if="!proposedItems(key).length" class="text-neutral-400">–</li>
                </ul>
              </div>
            </div>
            <ul v-if="proposedScalars.length" class="mt-3 text-sm space-y-0.5 border-t border-neutral-100 pt-2">
              <li v-for="sc in proposedScalars" :key="sc.key" class="flex justify-between gap-3">
                <span>{{ t('taxReturn.' + sc.key) }}</span>
                <span class="font-mono whitespace-nowrap">{{ sc.key.startsWith('disabled') ? sc.value : formatMoney(sc.value, 'CZK') }}</span>
              </li>
            </ul>

            <div v-if="filedImport.input_mismatches > 0" class="mt-3 text-sm font-medium text-danger-600">
              {{ t('taxReturn.filed_import_input_mismatch', { n: filedImport.input_mismatches }) }}
            </div>
            <div v-else-if="!filedImport.blocked" class="mt-3 text-sm font-medium text-success-800">
              {{ filedImport.diff.mismatched === 0 ? t('taxReturn.reconcile_all_match') : t('taxReturn.filed_import_input_match') }}
            </div>
            <div class="mt-2 overflow-x-auto border border-neutral-200 rounded-lg">
              <table class="w-full text-sm">
                <thead><tr class="text-left text-neutral-500 text-xs bg-neutral-50">
                  <th class="px-3 py-2 w-16">{{ t('taxReturn.reconcile_col_line') }}</th>
                  <th>{{ t('taxReturn.reconcile_col_label') }}</th>
                  <th class="px-3 whitespace-nowrap">{{ t('taxReturn.filed_import_col_kind') }}</th>
                  <th class="px-3 text-right whitespace-nowrap">{{ t('taxReturn.reconcile_col_our') }}</th>
                  <th class="px-3 text-right whitespace-nowrap">{{ t('taxReturn.reconcile_col_filed') }}</th>
                  <th class="px-3 text-right whitespace-nowrap">{{ t('taxReturn.reconcile_col_diff') }}</th>
                </tr></thead>
                <tbody>
                  <tr v-for="row in filedImport.diff.rows" :key="row.line" class="border-t border-neutral-100"
                    :class="row.match ? '' : (row.kind === 'input' ? 'bg-danger-50/60 dark:bg-danger-500/10' : 'bg-warning-50/60 dark:bg-warning-500/10')">
                    <td class="px-3 py-1.5 text-neutral-500 font-mono">{{ row.code }}</td>
                    <td>{{ row.label }}</td>
                    <td class="px-3 text-xs text-neutral-500 whitespace-nowrap">{{ t('taxReturn.filed_import_kind_' + row.kind) }}</td>
                    <td class="px-3 text-right font-mono whitespace-nowrap">{{ formatMoney(row.our_value, 'CZK') }}</td>
                    <td class="px-3 text-right font-mono whitespace-nowrap">{{ formatMoney(row.filed_value, 'CZK') }}</td>
                    <td class="px-3 text-right font-mono whitespace-nowrap" :class="row.match ? 'text-success-600' : 'text-danger-600 font-semibold'">
                      {{ row.diff >= 0 ? '+' : '' }}{{ formatMoney(row.diff, 'CZK') }}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
            <div v-if="!filedImport.status" class="mt-3 flex flex-wrap items-center gap-2">
              <button type="button" @click="applyFiledImport" :class="btnFilled('success')" data-testid="filed-import-apply"
                :disabled="!canApplyFiling"
                :title="filingDirty ? t('taxReturn.filed_import_dirty') : undefined">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                {{ filedImportApplying ? t('taxReturn.filed_import_applying') : t('taxReturn.filed_import_apply') }}
              </button>
              <span v-if="filingDirty" class="text-xs text-warning-700">{{ t('taxReturn.filed_import_dirty') }}</span>
            </div>
          </div>

          <template v-if="reconcileResult">
            <div class="mt-4 bg-neutral-50 dark:bg-neutral-800/60 border border-neutral-200 dark:border-neutral-700 rounded-md p-3 text-sm font-medium flex flex-wrap gap-x-4 gap-y-1">
              <span>{{ t('taxReturn.reconcile_filing_info', {
                forma: reconcileResult.filing.dapdpp_forma, verze: reconcileResult.filing.verze_pis,
                od: reconcileResult.filing.zdobd_od || '?', do: reconcileResult.filing.zdobd_do || '?' }) }}</span>
              <span>{{ t('taxReturn.reconcile_filing_company', {
                name: reconcileResult.filing.supplier.name || '?',
                ic: reconcileResult.filing.supplier.ic || '?',
                dic: reconcileResult.filing.supplier.dic || '?' }) }}</span>
            </div>
            <ul v-if="reconcileResult.warnings.length" class="bg-warning-50 border border-warning-500/40 rounded-md p-3 text-sm text-warning-700 mt-3 list-disc list-inside">
              <li v-for="w in reconcileResult.warnings" :key="w">{{ w }}</li>
            </ul>

            <template v-for="section in reconcileSections" :key="section.key">
            <h4 v-if="section.title" class="mt-5 text-xs font-semibold text-neutral-600" :data-testid="`reconcile-section-${section.key}`">{{ section.title }}</h4>
            <div class="mt-3 flex items-center gap-3 text-sm">
              <span v-if="section.diff.mismatched === 0" class="text-success-800 font-medium">{{ t('taxReturn.reconcile_all_match') }}</span>
              <span v-else class="text-danger-600 font-medium">
                {{ t('taxReturn.reconcile_summary', { matched: section.diff.matched, mismatched: section.diff.mismatched }) }}
              </span>
            </div>

            <div class="mt-2 overflow-x-auto border border-neutral-200 rounded-lg">
              <table class="w-full text-sm">
                <thead><tr class="text-left text-neutral-500 text-xs bg-neutral-50">
                  <th class="px-3 py-2 w-16">{{ t('taxReturn.reconcile_col_line') }}</th>
                  <th>{{ t('taxReturn.reconcile_col_label') }}</th>
                  <th class="px-3 text-right whitespace-nowrap">{{ t('taxReturn.reconcile_col_our') }}</th>
                  <th class="px-3 text-right whitespace-nowrap">{{ t('taxReturn.reconcile_col_filed') }}</th>
                  <th class="px-3 text-right whitespace-nowrap">{{ t('taxReturn.reconcile_col_diff') }}</th>
                </tr></thead>
                <tbody>
                  <tr v-for="row in section.diff.rows" :key="row.line" class="border-t border-neutral-100"
                    :class="row.match ? '' : 'bg-danger-50/60 dark:bg-danger-500/10'">
                    <td class="px-3 py-1.5 text-neutral-500 font-mono">{{ row.code }}</td>
                    <td>{{ row.label }}</td>
                    <td class="px-3 text-right font-mono whitespace-nowrap">{{ formatMoney(row.our_value, 'CZK') }}</td>
                    <td class="px-3 text-right font-mono whitespace-nowrap">
                      {{ formatMoney(row.filed_value, 'CZK') }}
                      <span v-if="!row.filed_present" class="text-[10px] text-neutral-400 ml-1">({{ t('taxReturn.reconcile_not_filed') }})</span>
                    </td>
                    <td class="px-3 text-right font-mono whitespace-nowrap" :class="row.match ? 'text-success-600' : 'text-danger-600 font-semibold'">
                      {{ row.diff >= 0 ? '+' : '' }}{{ formatMoney(row.diff, 'CZK') }}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>

            </template>

            <div v-if="extraEntries(reconcileResult.extra).length" class="mt-4">
              <div class="text-xs font-semibold text-neutral-600 mb-1">{{ t('taxReturn.reconcile_extra_title') }}</div>
              <ul class="text-xs text-neutral-500 space-y-0.5">
                <li v-for="e in extraEntries(reconcileResult.extra)" :key="e.key" class="flex justify-between gap-3">
                  <span>{{ e.label }} <span class="font-mono text-neutral-400">({{ e.key }})</span></span>
                  <span class="font-mono whitespace-nowrap">{{ formatMoney(e.value, 'CZK') }}</span>
                </li>
              </ul>
            </div>

            <div v-if="reconcileResult.amendment.kc_dppiv1 !== null" class="mt-4 border-t border-neutral-100 pt-3">
              <div class="text-xs font-semibold text-neutral-600 mb-1">{{ t('taxReturn.amendment_title') }}</div>
              <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-sm">
                <div>
                  <div class="text-xs uppercase text-neutral-500">{{ t('taxReturn.amendment_new_tax') }}</div>
                  <div class="font-mono font-semibold">{{ formatMoney(reconcileResult.amendment.kc_dppiv1 ?? 0, 'CZK') }}</div>
                </div>
                <div>
                  <div class="text-xs uppercase text-neutral-500">{{ t('taxReturn.amendment_last_known_tax') }}</div>
                  <div class="font-mono font-semibold">{{ formatMoney(reconcileResult.amendment.kc_dppiv2 ?? 0, 'CZK') }}</div>
                </div>
                <div>
                  <div class="text-xs uppercase text-neutral-500">{{ t('taxReturn.amendment_difference') }}</div>
                  <div class="font-mono font-semibold">{{ formatMoney(reconcileResult.amendment.kc_dppiv3 ?? 0, 'CZK') }}</div>
                </div>
                <template v-if="reconcileResult.amendment.kc_dppiv4 || reconcileResult.amendment.kc_dppiv5">
                  <div>
                    <div class="text-xs uppercase text-neutral-500">{{ t('taxReturn.amendment_new_loss') }}</div>
                    <div class="font-mono font-semibold">{{ formatMoney(reconcileResult.amendment.kc_dppiv4 ?? 0, 'CZK') }}</div>
                  </div>
                  <div>
                    <div class="text-xs uppercase text-neutral-500">{{ t('taxReturn.last_known_loss') }}</div>
                    <div class="font-mono font-semibold">{{ formatMoney(reconcileResult.amendment.kc_dppiv5 ?? 0, 'CZK') }}</div>
                  </div>
                  <div>
                    <div class="text-xs uppercase text-neutral-500">{{ t('taxReturn.amendment_difference') }}</div>
                    <div class="font-mono font-semibold">{{ formatMoney(reconcileResult.amendment.kc_dppiv6 ?? 0, 'CZK') }}</div>
                  </div>
                </template>
              </div>
            </div>
          </template>
        </div>

        <div v-if="type === 'fo'" class="bg-surface border border-neutral-200 rounded-lg p-5">
          <div class="flex items-center justify-between mb-3">
            <h3 class="text-sm font-semibold">{{ t('taxReturn.insurance_title') }}</h3>
            <button type="button" @click="loadInsurance" :disabled="insuranceLoading"
              class="inline-flex items-center gap-1.5 h-8 px-3 rounded-md text-sm bg-primary-600 text-white disabled:opacity-50">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h5M20 20v-5h-5M4 9a8 8 0 0 1 14-3M20 15a8 8 0 0 1-14 3" /></svg>
              {{ insurance ? t('taxReturn.reload') : t('taxReturn.compute') }}
            </button>
          </div>
          <div v-if="insuranceLoading" class="text-sm text-neutral-400">{{ t('common.loading') }}…</div>
          <div v-else-if="insurance" class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div class="border border-neutral-200 rounded-md p-3">
              <div class="text-xs font-semibold text-neutral-600 mb-2">{{ t('taxReturn.social') }}</div>
              <div class="text-sm space-y-1">
                <div class="flex justify-between"><span>{{ t('taxReturn.assessment_base') }}</span><span class="font-mono">{{ formatMoney(insurance.social.assessment_base, 'CZK') }}</span></div>
                <div class="flex justify-between font-semibold"><span>{{ t('taxReturn.insurance') }}</span><span class="font-mono">{{ formatMoney(insurance.social.insurance, 'CZK') }}</span></div>
                <div class="flex justify-between"><span>{{ t('taxReturn.balance_due') }}</span><span class="font-mono">{{ formatMoney(insurance.social.balance_due, 'CZK') }}</span></div>
                <div class="flex justify-between"><span>{{ t('taxReturn.monthly_advance') }}</span><span class="font-mono">{{ formatMoney(insurance.social.monthly_advance, 'CZK') }}</span></div>
                <div v-if="insurance.social.sickness?.insured" class="flex justify-between text-neutral-500"><span>{{ t('taxReturn.sickness') }}</span><span class="font-mono">{{ formatMoney(insurance.social.sickness.monthly_premium, 'CZK') }}/{{ t('taxReturn.month') }}</span></div>
              </div>
            </div>
            <div class="border border-neutral-200 rounded-md p-3">
              <div class="text-xs font-semibold text-neutral-600 mb-2">{{ t('taxReturn.health') }}</div>
              <div class="text-sm space-y-1">
                <div class="flex justify-between"><span>{{ t('taxReturn.assessment_base') }}</span><span class="font-mono">{{ formatMoney(insurance.health.assessment_base, 'CZK') }}</span></div>
                <div class="flex justify-between font-semibold"><span>{{ t('taxReturn.insurance') }}</span><span class="font-mono">{{ formatMoney(insurance.health.insurance, 'CZK') }}</span></div>
                <div class="flex justify-between"><span>{{ t('taxReturn.balance_due') }}</span><span class="font-mono">{{ formatMoney(insurance.health.balance_due, 'CZK') }}</span></div>
                <div class="flex justify-between"><span>{{ t('taxReturn.monthly_advance') }}</span><span class="font-mono">{{ formatMoney(insurance.health.monthly_advance, 'CZK') }}</span></div>
              </div>
            </div>
            <div class="md:col-span-2 text-xs text-neutral-500">{{ insurance.deadlines.note }}</div>
            <div class="md:col-span-2 flex flex-wrap gap-2">
              <button type="button" @click="downloadInsurancePdf" :class="btnOutline()">
                <svg aria-hidden="true" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path :d="ICONS.download" /></svg>
                {{ t('taxReturn.download_insurance_pdf') }}
              </button>
              <button v-if="insurance.year === year && insurance.cssz_xml_available" type="button"
                @click="downloadCsszXml" :class="btnOutline()">
                <svg aria-hidden="true" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path :d="ICONS.download" /></svg>
                {{ t('taxReturn.cssz_xml') }}
              </button>
              <button type="button" @click="downloadHealthPdf" :class="btnOutline()">
                <svg aria-hidden="true" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path :d="ICONS.download" /></svg>
                {{ t('taxReturn.health_pdf') }}
              </button>
            </div>
            <p v-if="insurance.year === year && !insurance.cssz_xml_available" class="md:col-span-2 text-xs text-neutral-600">
              {{ t('taxReturn.cssz_xml_unsupported', { year }) }}
            </p>
          </div>
        </div>

      </section>

      <!-- Zálohy na daň a pojistné (E9) — vlastní záložka: v Exportu je nikdo nehledal. -->
      <section v-show="activeTab === 'zalohy'" class="space-y-4">
        <!-- ── Zálohy na daň a pojistné (E9) ── -->
        <div class="bg-surface border border-neutral-200 rounded-lg p-5">
          <div class="flex items-center justify-between mb-1 flex-wrap gap-2">
            <h3 class="text-sm font-semibold">{{ t('taxReturn.advances_title') }}</h3>
            <div class="flex gap-2 flex-wrap">
              <button type="button" @click="reloadAdvances" :disabled="advancesLoading"
                class="inline-flex items-center gap-1.5 h-8 px-3 rounded-md text-sm border border-neutral-300 disabled:opacity-50 whitespace-nowrap">
                {{ advances.length ? t('taxReturn.reload') : t('taxReturn.compute') }}
              </button>
              <button type="button" @click="generateAdvances" :disabled="advancesBusy || !isFinal"
                class="inline-flex items-center gap-1.5 h-8 px-3 rounded-md text-sm border border-neutral-300 disabled:opacity-50 whitespace-nowrap">
                {{ t('taxReturn.advances_generate') }}
              </button>
              <button type="button" @click="generateAdvancesForPeriod" :disabled="advancesBusy"
                class="inline-flex items-center gap-1.5 h-8 px-3 rounded-md text-sm border border-neutral-300 disabled:opacity-50 whitespace-nowrap"
                :title="t('taxReturn.advances_generate_period_hint')">
                {{ t('taxReturn.advances_generate_period') }}
              </button>
              <button type="button" @click="matchAdvances" :disabled="advancesBusy"
                class="inline-flex items-center gap-1.5 h-8 px-3 rounded-md text-sm bg-primary-600 text-white disabled:opacity-50 whitespace-nowrap">
                {{ t('taxReturn.advances_match') }}
              </button>
            </div>
          </div>
          <p class="text-xs text-neutral-500 mb-3">{{ t('taxReturn.advances_hint') }}</p>
          <p v-if="advancesMsg" class="text-xs text-primary-600 mb-2">{{ advancesMsg }}</p>

          <div v-if="advancesLoading" class="text-sm text-neutral-400">{{ t('common.loading') }}…</div>
          <div v-else-if="advances.length" class="overflow-x-auto">
            <div class="flex justify-end mb-2">
              <button type="button" @click="confirmAllAdvances" :disabled="advancesBusy"
                class="h-7 px-2.5 rounded-md text-xs border border-success-300 text-success-800 disabled:opacity-50">
                {{ t('taxReturn.advances_confirm_all') }}
              </button>
            </div>
            <table class="w-full text-sm">
              <thead>
                <tr class="text-left text-xs text-neutral-500 border-b border-neutral-200">
                  <th class="py-1.5 pr-2">{{ t('taxReturn.advance_kind') }}</th>
                  <th class="py-1.5 pr-2">{{ t('taxReturn.advance_due') }}</th>
                  <th class="py-1.5 pr-2 text-right">{{ t('taxReturn.advance_amount') }}</th>
                  <th class="py-1.5 pr-2">{{ t('taxReturn.advance_vs') }}</th>
                  <th class="py-1.5 pr-2">{{ t('taxReturn.advance_status') }}</th>
                  <th class="py-1.5 pr-2 text-right">{{ t('taxReturn.advance_paid') }}</th>
                  <th class="py-1.5 pr-2 text-right">{{ t('taxReturn.advance_actions') }}</th>
                </tr>
              </thead>
              <tbody>
                <template v-for="a in advances" :key="a.id">
                <tr class="border-b border-neutral-100">
                  <td class="py-1.5 pr-2">{{ advanceKindLabel(a.advance_kind) }}</td>
                  <td class="py-1.5 pr-2 font-mono">{{ a.due_date }}</td>
                  <td class="py-1.5 pr-2 text-right font-mono">
                    <template v-if="editingAmountId === a.id">
                      <TaxAmountInput small v-model="editAmountValue" :error="editAmountError()" @unreadable="editAmountUnreadable = $event"
                        class="w-28! text-right" :aria-label="t('taxReturn.advance_amount')" data-testid="edit-amount" />
                      <button type="button" @click="saveEditAmount(a)" :disabled="advancesBusy || editAmountError() !== ''"
                        class="ml-1 text-xs text-primary-600">{{ t('common.save') }}</button>
                      <button type="button" @click="editingAmountId = null" class="ml-1 text-xs text-neutral-400">×</button>
                    </template>
                    <template v-else>
                      {{ formatMoney(a.amount, 'CZK') }}
                      <button v-if="a.status === 'planned'" type="button" @click="startEditAmount(a)"
                        class="ml-1 text-xs text-neutral-400 hover:text-primary-600">✎</button>
                    </template>
                  </td>
                  <td class="py-1.5 pr-2 font-mono text-neutral-500">{{ a.variable_symbol || '—' }}</td>
                  <td class="py-1.5 pr-2">
                    <span v-if="a.status === 'paid'" class="text-success-600">
                      {{ t('taxReturn.advance_paid_status') }}
                      <span v-if="a.paid_source === 'manual'" class="text-[10px] text-neutral-400">({{ t('taxReturn.advance_paid_manual') }})</span>
                      <span v-if="a.match_confidence === 'uncertain'" class="block text-xs text-warning-700" data-testid="advance-uncertain">{{ t('taxReturn.advance_uncertain') }}</span>
                    </span>
                    <span v-else-if="a.is_overdue" class="text-danger-500">{{ t('taxReturn.advance_overdue') }}</span>
                    <span v-else class="text-neutral-500">{{ t('taxReturn.advance_planned') }}</span>
                  </td>
                  <td class="py-1.5 pr-2 text-right font-mono">{{ a.status === 'paid' ? formatMoney(a.paid_amount, 'CZK') : '—' }}</td>
                  <td class="py-1.5 pr-2 text-right whitespace-nowrap">
                    <button v-if="a.status === 'planned'" type="button" @click="startPayment(a)" :disabled="advancesBusy || payingId === a.id"
                      class="text-xs text-success-800 hover:underline disabled:opacity-50" data-testid="advance-confirm">{{ t('taxReturn.advance_confirm') }}</button>
                    <template v-else>
                      <button v-if="a.match_confidence === 'uncertain'" type="button" @click="confirmAdvance(a)" :disabled="advancesBusy"
                        class="mr-2 text-xs text-success-800 hover:underline" data-testid="advance-confirm-bank">{{ t('taxReturn.advance_confirm_bank', { amount: formatMoney(a.paid_amount, 'CZK') }) }}</button>
                      <button type="button" @click="unconfirmAdvance(a)" :disabled="advancesBusy" data-testid="advance-unconfirm"
                        class="text-xs text-neutral-500 hover:underline">{{ t(a.paid_source === 'manual' ? 'taxReturn.advance_unconfirm' : 'taxReturn.advance_unmatch') }}</button>
                    </template>
                  </td>
                </tr>
                <tr v-if="payingId === a.id && a.status === 'planned'" class="border-b border-neutral-100">
                  <td colspan="7" class="py-2">
                    <AdvancePaymentForm :schedule="a" :busy="advancesBusy" :errors="paymentErrors" @confirm="confirmAdvance(a, $event)" @cancel="payingId = null" />
                  </td>
                </tr>
                </template>
              </tbody>
            </table>
          </div>
          <EmptyState v-else dense accent="neutral" icon="coin" :title="t('taxReturn.advances_empty')" />
        </div>
      </section>

      <!-- #46 — rozhodnutí FÚ o zálohách (§174 DŘ): taky vlastní záložka, jen pro PO. -->
      <section v-show="activeTab === 'rozhodnuti'" class="space-y-4">

        <!-- ── #46 — rozhodnutí FÚ o zálohách (§174) + předpis placení záloh NAPŘÍČ ROKY (jen daň §38a, PO) ── -->
        <div v-if="type === 'po'" class="bg-surface border border-neutral-200 rounded-lg p-5">
          <div class="flex items-center justify-between mb-1 flex-wrap gap-2">
            <h3 class="text-sm font-semibold">{{ t('taxReturn.overrides_section_title') }}</h3>
            <button type="button" @click="openNewOverride" :disabled="overridesBusy || editingOverrideId === 0"
              class="inline-flex items-center gap-1.5 h-8 px-3 rounded-md text-sm border border-neutral-300 disabled:opacity-50 whitespace-nowrap">
              {{ t('taxReturn.overrides_add') }}
            </button>
          </div>
          <p class="text-xs text-neutral-500 mb-3">{{ t('taxReturn.overrides_section_hint') }}</p>
          <p v-if="overridesMsg" class="text-xs text-primary-600 mb-2">{{ overridesMsg }}</p>

          <!-- Editor rozhodnutí (nové / úprava) -->
          <form v-if="editingOverrideId !== null" :key="overrideFormKey" class="mb-3 rounded-md border border-neutral-200 bg-neutral-50 p-3 grid grid-cols-2 md:grid-cols-6 gap-2 items-start"
            data-testid="override-form" @submit.prevent="saveOverrideEntry">
            <label class="text-xs">{{ t('taxReturn.overrides_from') }}
              <TaxDateInput v-model="overrideForm.effective_from" :unreadable="unreadableOverrideDates" required class="mt-1 w-full h-8 px-2 border border-neutral-300 rounded-md text-sm" /></label>
            <label class="text-xs">{{ t('taxReturn.overrides_to') }}
              <TaxDateInput v-model="overrideForm.effective_to" :unreadable="unreadableOverrideDates" :placeholder="t('taxReturn.overrides_to_open')" data-testid="override-to"
                class="mt-1 w-full h-8 px-2 border border-neutral-300 rounded-md text-sm" /></label>
            <label class="text-xs">{{ t('taxReturn.advances_periodicity') }}
              <select v-model="overrideForm.periodicity" class="mt-1 w-full h-8 px-2 border border-neutral-300 rounded-md text-sm">
                <option value="quarterly">{{ t('taxReturn.advances_periodicity_quarterly') }}</option>
                <option value="semiannual">{{ t('taxReturn.advances_periodicity_semiannual') }}</option>
                <option value="annual">{{ t('taxReturn.advances_periodicity_annual') }}</option>
                <option value="none">{{ t('taxReturn.advances_periodicity_none') }}</option>
              </select>
            </label>
            <label class="text-xs">{{ t('taxReturn.advance_amount') }}
              <TaxAmountInput small step="any" v-model="overrideForm.amount" :error="overrideAmountError()" @unreadable="overrideUnreadable = $event" data-testid="override-amount" /></label>
            <label class="text-xs md:col-span-2">{{ t('taxReturn.advances_override_note') }}
              <input type="text" v-model="overrideForm.note" maxlength="255" class="mt-1 w-full h-8 px-2 border border-neutral-300 rounded-md text-sm" /></label>
            <div class="col-span-2 md:col-span-6 flex gap-2">
              <button type="submit" :disabled="overridesBusy || overrideAmountError() !== ''"
                class="h-8 px-3 rounded-md text-sm bg-primary-600 text-white disabled:opacity-50">{{ t('common.save') }}</button>
              <button type="button" @click="editingOverrideId = null" :disabled="overridesBusy"
                class="h-8 px-3 rounded-md text-sm border border-neutral-300 disabled:opacity-50">{{ t('common.cancel') }}</button>
            </div>
          </form>

          <!-- Tabulka rozhodnutí FÚ napříč roky -->
          <div v-if="overridesList.length" class="overflow-x-auto mb-5">
            <table class="w-full text-sm">
              <thead>
                <tr class="text-left text-xs text-neutral-500 border-b border-neutral-200">
                  <th class="py-1.5 pr-2">{{ t('taxReturn.overrides_from') }}</th>
                  <th class="py-1.5 pr-2">{{ t('taxReturn.overrides_to') }}</th>
                  <th class="py-1.5 pr-2">{{ t('taxReturn.advances_periodicity') }}</th>
                  <th class="py-1.5 pr-2 text-right">{{ t('taxReturn.advance_amount') }}</th>
                  <th class="py-1.5 pr-2">{{ t('taxReturn.advances_override_note') }}</th>
                  <th class="py-1.5 pr-2 text-right">{{ t('taxReturn.advance_actions') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="o in overridesList" :key="o.id" class="border-b border-neutral-100">
                  <td class="py-1.5 pr-2 font-mono">{{ o.effective_from }}</td>
                  <td class="py-1.5 pr-2 font-mono">{{ o.effective_to || t('taxReturn.overrides_to_open') }}</td>
                  <td class="py-1.5 pr-2">{{ t('taxReturn.advances_periodicity_' + o.periodicity) }}</td>
                  <td class="py-1.5 pr-2 text-right font-mono">{{ formatMoney(o.amount, 'CZK') }}</td>
                  <td class="py-1.5 pr-2 text-neutral-500">{{ o.note || '—' }}</td>
                  <td class="py-1.5 pr-2 text-right whitespace-nowrap">
                    <button type="button" @click="openEditOverride(o)" :disabled="overridesBusy"
                      class="text-xs text-primary-600 hover:underline">{{ t('common.edit') }}</button>
                    <button type="button" @click="deleteOverrideEntry(o)" :disabled="overridesBusy"
                      class="ml-2 text-xs text-danger-600 hover:underline">{{ t('common.delete') }}</button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <EmptyState v-else dense accent="neutral" icon="doc" class="mb-5" :title="t('taxReturn.overrides_empty')" />

          <!-- Předpis placení záloh napříč roky (stav auto-párováním #46) -->
          <h4 class="text-sm font-semibold mb-1">{{ t('taxReturn.overrides_schedule_title') }}</h4>
          <p class="text-xs text-neutral-500 mb-2">{{ t('taxReturn.overrides_schedule_hint') }}</p>
          <div v-if="overridesLoading" class="text-sm text-neutral-400">{{ t('common.loading') }}…</div>
          <div v-else-if="allSchedules.length" class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead>
                <tr class="text-left text-xs text-neutral-500 border-b border-neutral-200">
                  <th class="py-1.5 pr-2">{{ t('taxReturn.advance_due') }}</th>
                  <th class="py-1.5 pr-2 text-right">{{ t('taxReturn.advance_amount') }}</th>
                  <th class="py-1.5 pr-2">{{ t('taxReturn.advance_status') }}</th>
                  <th class="py-1.5 pr-2 text-right">{{ t('taxReturn.advance_paid') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="a in allSchedules" :key="a.id" class="border-b border-neutral-100">
                  <td class="py-1.5 pr-2 font-mono">{{ a.due_date }}</td>
                  <td class="py-1.5 pr-2 text-right font-mono">{{ formatMoney(a.amount, 'CZK') }}</td>
                  <td class="py-1.5 pr-2">
                    <span :class="a.status === 'paid' ? 'text-success-600' : a.is_overdue ? 'text-danger-500' : 'text-neutral-500'">
                      {{ scheduleStatusLabel(a) }}
                      <span v-if="a.status === 'paid' && a.paid_source === 'manual'" class="text-[10px] text-neutral-400">({{ t('taxReturn.advance_paid_manual') }})</span>
                    </span>
                  </td>
                  <td class="py-1.5 pr-2 text-right font-mono">{{ a.status === 'paid' ? formatMoney(a.paid_amount, 'CZK') : '—' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <EmptyState v-else dense accent="neutral" icon="coin" :title="t('taxReturn.advances_empty')" />
        </div>
      </section>
    </template>
  </div>
</template>
