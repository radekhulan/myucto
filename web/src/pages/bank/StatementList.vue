<script setup lang="ts">
import { useWindowRefresh } from '@/composables/useWindowRefresh'
import { ref, computed, onMounted, onUnmounted, onBeforeUnmount, watch } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useIsPhone } from '@/composables/useIsPhone'
import RowActionsMenu, { type RowAction } from '@/components/ui/RowActionsMenu.vue'
import { useI18n } from 'vue-i18n'
import { bankApi, type BankStatement, type BankAccountOption, type ImportResult, type AmbiguousAccount, type IgnoreNoticePreview, type IgnoreNoticeDecision } from '@/api/bank'
import { clientsApi, type Client } from '@/api/clients'
import type { AxiosError } from 'axios'
import { formatMoney, formatDate } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { apiErrorMessage } from '@/api/errors'
import { bankReconciliationCandidates } from '@/utils/bankConnectionError'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import Modal from '@/components/ui/Modal.vue'
import FilterBar, { type FilterChip } from '@/components/ui/FilterBar.vue'
import SavedFiltersMenu from '@/components/ui/SavedFiltersMenu.vue'
import { useSavedFilters, savedFilterTone, type SavedFilterTone } from '@/composables/useSavedFilters'
import type { SavedFilter } from '@/api/preferences'
import { formatAccountNumber } from '@/utils/bankAccount'
import { statementClosingBalance, statementGpcUrl, statementGpcTitle, statementHasGpc } from '@/utils/bankStatement'
import { downloadApiFile } from '@/utils/downloadFile'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import EmptyState from '@/components/ui/EmptyState.vue'
import BankReconciliationConfirmation from '@/components/bank/BankReconciliationConfirmation.vue'
import type { BankReconciliationCandidate } from '@/types/bankReconciliation'

// embedded = vykresleno jako záložka „Bankovní výpisy" uvnitř BankPage.vue
// (hlavičku stránky dodává obálka, tady zůstávají jen akční tlačítka).
defineProps<{ embedded?: boolean }>()

const { t, tm, rt, locale } = useI18n()
const toast = useToast()
const authStore = useAuthStore()
const supplierStore = useSupplierStore()
const isAdmin = computed(() => authStore.isCompanyAdminRole)
const isDoubleEntry = computed(() => !authStore.isClientRole && authStore.hasCommercialFeatures && supplierStore.currentSupplier?.accounting_mode === 'double_entry'
  && supplierStore.currentSupplier?.accounting_enabled !== false)

const router = useRouter()
const route = useRoute()
const statements = ref<BankStatement[]>([])
const loading = ref(false)

// Filtry rok / měsíc / účet — stejný design jako přehled faktur. Rok defaultně „vše"
// (výpisy se hromadí přes víc let, poslední rok by řadu z nich skryl).
const DEFAULT_YEAR = new Date().getFullYear()
const yearFilter = ref<number | ''>('')
const monthFilter = ref<number | ''>('')
const accountFilter = ref<string>('')
const bankCodeFilter = ref<string>('')
const counterpartyAccountFilter = ref<string>('')
const clientFilter = ref<number | ''>('')
const amountFilter = ref<string>('')
const postingFilter = ref<'' | 'unposted'>('')
const years = ref<number[]>([])
const accounts = ref<BankAccountOption[]>([])
const counterparties = ref<Client[]>([])
const counterpartiesLoading = ref(false)
const counterpartiesTotal = ref(0)
const selectedCounterparty = ref<Client | null>(null)
let counterpartySearchVersion = 0
let counterpartySelectionVersion = 0
const counterpartySelection = computed({
  get: () => clientFilter.value === '' ? null : clientFilter.value,
  set: (value: number | null) => { clientFilter.value = value ?? '' },
})
const counterpartyOptions = computed(() => counterparties.value.map(c => ({ value: c.id, label: c.company_name })))
const selectedCounterpartyOption = computed(() => clientFilter.value === '' ? null : {
  value: clientFilter.value,
  label: selectedCounterparty.value?.id === clientFilter.value ? selectedCounterparty.value.company_name : `#${clientFilter.value}`,
})
watch(clientFilter, async id => {
  const version = ++counterpartySelectionVersion
  selectedCounterparty.value = null
  if (id === '') return
  const existing = counterparties.value.find(c => c.id === id)
  if (existing) { selectedCounterparty.value = existing; return }
  try {
    const client = await clientsApi.get(id)
    if (version === counterpartySelectionVersion) selectedCounterparty.value = client
  } catch {}
})
const accountFilterKey = computed({
  get: () => accountFilter.value ? `${accountFilter.value}|${bankCodeFilter.value}` : '',
  set: (value: string) => {
    const separator = value.lastIndexOf('|')
    accountFilter.value = separator >= 0 ? value.slice(0, separator) : value
    bankCodeFilter.value = separator >= 0 ? value.slice(separator + 1) : ''
  },
})

// `tm()` vrací raw pole zpráv, `rt()` zformátuje jednotlivé položky (interpolace).
const monthOptions = computed(() => (tm('common.months_short') as unknown as string[]).map(m => rt(m)))
// Dropdown roků: z dat doplněný o aktuální + aktuálně zvolený (kdyby v datech nebyl).
const yearOptions = computed(() => {
  const set = new Set<number>(years.value)
  set.add(DEFAULT_YEAR)
  if (typeof yearFilter.value === 'number') set.add(yearFilter.value)
  return [...set].sort((a, b) => b - a)
})
const activeFilterCount = computed(() => {
  let n = 0
  if (monthFilter.value !== '') n++
  if (accountFilter.value !== '') n++
  if (counterpartyAccountFilter.value !== '') n++
  if (clientFilter.value !== '') n++
  if (amountFilter.value !== '') n++
  if (postingFilter.value !== '') n++
  return n
})
function accountLabel(a: BankAccountOption): string {
  const num = formatAccountNumber(a.account_number, a.bank_code)
  return a.label ? `${num} - ${a.label}` : num
}
// „Filtr je aktivní" = zúžení oproti zobrazení všeho (rok ≠ vše / měsíc / účet).
const filtersActive = computed(() => yearFilter.value !== '' || monthFilter.value !== '' || accountFilter.value !== ''
  || counterpartyAccountFilter.value !== '' || clientFilter.value !== '' || amountFilter.value !== ''
  || postingFilter.value !== '')
function resetFilters() {
  yearFilter.value = ''
  monthFilter.value = ''
  accountFilter.value = ''
  bankCodeFilter.value = ''
  counterpartyAccountFilter.value = ''
  clientFilter.value = ''
  amountFilter.value = ''
  postingFilter.value = ''
}

/**
 * Aktivní filtry jako odstranitelné chipy — stejný vzor jako u seznamů faktur.
 * Filtry jsou sbalené za tlačítko „Filtry (N)", takže co je zapnuté musí být
 * vidět i se zavřenou lištou. Rok se ukazuje (na rozdíl od faktur) proto, že tady
 * je výchozí hodnota „všechny roky" — když je vybraný, je to skutečné zúžení.
 */
const filterChips = computed<FilterChip[]>(() => {
  const chips: FilterChip[] = []
  if (yearFilter.value !== '') chips.push({ key: 'year', value: String(yearFilter.value) })
  if (monthFilter.value !== '') {
    chips.push({ key: 'month', value: monthOptions.value[Number(monthFilter.value) - 1] ?? String(monthFilter.value) })
  }
  if (accountFilter.value !== '') {
    const a = accounts.value.find(x => x.account_number === accountFilter.value)
    chips.push({ key: 'account', value: a ? accountLabel(a) : accountFilter.value })
  }
  if (clientFilter.value !== '') {
    chips.push({ key: 'client', value: selectedCounterpartyOption.value!.label })
  }
  if (amountFilter.value !== '') chips.push({ key: 'amount', value: String(amountFilter.value) })
  if (postingFilter.value !== '') chips.push({ key: 'posting', value: t('bank.posting_filter_unposted_statements') })
  return chips
})

function clearFilter(key: string) {
  switch (key) {
    case 'year': yearFilter.value = ''; monthFilter.value = ''; break
    case 'month': monthFilter.value = ''; break
    case 'account': accountFilter.value = ''; bankCodeFilter.value = ''; break
    case 'client': clientFilter.value = ''; break
    case 'amount': amountFilter.value = ''; break
    case 'posting': postingFilter.value = ''; break
  }
}

/** Stejný tvar jako syncFiltersToUrl — sdílený se saved views (§ uložené pohledy). */
function buildQuery(): Record<string, string> {
  const q: Record<string, string> = {}
  if (yearFilter.value !== '') q.year = String(yearFilter.value)
  if (monthFilter.value !== '') q.month = String(monthFilter.value)
  if (accountFilter.value) q.account = accountFilter.value
  if (bankCodeFilter.value) q.bank = bankCodeFilter.value
  if (counterpartyAccountFilter.value) q.counterparty_account = counterpartyAccountFilter.value
  if (clientFilter.value !== '') q.client_id = String(clientFilter.value)
  if (amountFilter.value !== '') q.amount = amountFilter.value
  if (postingFilter.value) q.posting_status = postingFilter.value
  return q
}
// Uložený pohled = přesně stejný tvar query jako v URL — znovupoužijeme parser,
// zbytek (page reset, URL sync, debounced load) obstará watch nad filtry.
function applyQueryToPage(q: Record<string, string>) {
  loadFiltersFromQuery(q)
}
const saved = useSavedFilters('bank_statements', { getQuery: buildQuery, applyQuery: applyQueryToPage })

/**
 * Řádek pohledů = uložené filtry vytažené z dropdownu do záložek nad seznamem.
 * Stejný vzor jako u vydaných faktur / deníku (InvoiceList.vue, Journal.vue).
 */
const VIEW_DOT_CLASS: Record<SavedFilterTone, string> = {
  danger:  'bg-danger-500',
  warning: 'bg-warning-500',
  success: 'bg-success-500',
  neutral: 'bg-neutral-300',
}
function viewDotClass(f: SavedFilter): string {
  return VIEW_DOT_CLASS[savedFilterTone(f.payload)]
}
function onViewClick(f: SavedFilter) {
  if (saved.activeId.value === f.id) saved.clearActive()
  else saved.apply(f)
}
const uploading = ref(false)
const scanning = ref(false)
// Tlačítko „Skenovat adresář" jen když je v cfg.php nastavený bank_import.scan_root.
const scanConfigured = ref(false)
const lastResult = ref<ImportResult | null>(null)
const error = ref('')
// Výpisy, jejichž pohyby import uložil, ale nezpracoval — přes celý scope, ne stránku.
const processingFailedStatements = ref(0)

// #167: výpis u víceměnového účtu se sdíleným číslem účtu — server vrátí 409
// `ambiguous_account_currency` se seznamem měnových variant; necháme uživatele zvolit
// cílový účet a soubor nahrajeme znovu s account_id. Modal řešíme přes Promise, aby
// se sekvenční smyčka uploadu pozastavila do volby uživatele.
const ambiguityModal = ref<{ fileName: string; candidates: AmbiguousAccount[] } | null>(null)
const ambiguitySelected = ref<number | null>(null)
let ambiguityResolver: ((accountId: number | null) => void) | null = null
const reconciliationModal = ref<{ fileName: string; candidates: BankReconciliationCandidate[] } | null>(null)
const reconciliationBusy = ref(false)
let reconciliationResolver: ((confirmationKeys: string[] | null) => void) | null = null

function ambiguousCandidates(e: unknown): AmbiguousAccount[] | null {
  const err = e as AxiosError<{ error?: { code?: string; candidates?: AmbiguousAccount[] } }>
  const data = err?.response?.data?.error
  if (data?.code === 'ambiguous_account_currency' && Array.isArray(data.candidates)) {
    return data.candidates
  }
  return null
}

function askForAccount(fileName: string, candidates: AmbiguousAccount[]): Promise<number | null> {
  ambiguitySelected.value = candidates[0]?.account_id ?? null
  ambiguityModal.value = { fileName, candidates }
  return new Promise(resolve => { ambiguityResolver = resolve })
}

function confirmAmbiguity() {
  const id = ambiguitySelected.value
  ambiguityModal.value = null
  ambiguityResolver?.(id)
  ambiguityResolver = null
}

function cancelAmbiguity() {
  ambiguityModal.value = null
  ambiguityResolver?.(null)
  ambiguityResolver = null
}

function askForReconciliation(fileName: string, candidates: BankReconciliationCandidate[]): Promise<string[] | null> {
  reconciliationBusy.value = false
  reconciliationModal.value = { fileName, candidates }
  return new Promise(resolve => { reconciliationResolver = resolve })
}

function confirmReconciliation() {
  const keys = reconciliationModal.value?.candidates.map(candidate => candidate.confirmation_key) ?? null
  reconciliationBusy.value = true
  reconciliationModal.value = null
  reconciliationResolver?.(keys)
  reconciliationResolver = null
}

function cancelReconciliation() {
  reconciliationModal.value = null
  reconciliationResolver?.(null)
  reconciliationResolver = null
}

async function onScan() {
  scanning.value = true
  error.value = ''
  try {
    const r = await bankApi.scan()
    toast.success(t('bank.scan_done', { scanned: r.scanned, imported: r.imported, duplicate: r.duplicate, errors: r.errors }))
    await load()
  } catch (e: any) {
    toast.error(apiErrorMessage(e, t('bank.scan_failed')))
  } finally {
    scanning.value = false
  }
}
const page = ref(1)
const total = ref(0)
const perPage = ref(50)
const totalPages = computed(() => Math.max(1, Math.ceil(total.value / perPage.value)))
const rangeFrom = computed(() => (total.value === 0 ? 0 : (page.value - 1) * perPage.value + 1))
const rangeTo = computed(() => Math.min(page.value * perPage.value, total.value))

async function load() {
  loading.value = true
  try {
    const r = await bankApi.list({
      page: page.value,
      year: yearFilter.value,
      month: monthFilter.value,
      account: accountFilter.value || undefined,
      bank_code: bankCodeFilter.value || undefined,
      counterparty_account: counterpartyAccountFilter.value || undefined,
      client_id: clientFilter.value,
      amount: amountFilter.value,
      posting_status: postingFilter.value,
    })
    statements.value = r.items
    total.value = r.total
    perPage.value = r.limit
    years.value = r.years
    accounts.value = r.accounts
    scanConfigured.value = r.scan_configured
    processingFailedStatements.value = r.processing_failed_statements ?? 0
  } finally { loading.value = false }
}

async function searchCounterparties(query: string) {
  const version = ++counterpartySearchVersion
  counterpartiesLoading.value = true
  try {
    const result = await clientsApi.list({ q: query.trim() || undefined, role: 'all', page: 1, per_page: 50, sort: 'name' })
    if (version === counterpartySearchVersion) {
      counterparties.value = result.data
      counterpartiesTotal.value = result.meta.total
    }
  } catch {
    if (version === counterpartySearchVersion) {
      counterparties.value = []
      counterpartiesTotal.value = 0
    }
  } finally {
    if (version === counterpartySearchVersion) counterpartiesLoading.value = false
  }
}
onUnmounted(() => {
  counterpartySearchVersion++
  counterpartySelectionVersion++
})
function goToPage(p: number) {
  const np = Math.min(Math.max(1, p), totalPages.value)
  if (np !== page.value) { page.value = np; load() }
}

// Filtry ↔ URL query (stejný pattern jako přehledy faktur — reset na menu link click).
let suppressUrlSync = false
function loadFiltersFromQuery(q: typeof route.query) {
  yearFilter.value = typeof q.year === 'string' && q.year !== '' && q.year !== 'all'
    ? Number(q.year)
    : ''
  monthFilter.value = typeof q.month === 'string' && q.month !== '' ? Number(q.month) : ''
  accountFilter.value = typeof q.account === 'string' ? q.account : ''
  bankCodeFilter.value = typeof q.bank === 'string' ? q.bank : ''
  counterpartyAccountFilter.value = typeof q.counterparty_account === 'string' ? q.counterparty_account : ''
  const clientId = typeof q.client_id === 'string' ? q.client_id : q.vendor_id
  clientFilter.value = typeof clientId === 'string' && Number(clientId) > 0 ? Number(clientId) : ''
  amountFilter.value = typeof q.amount === 'string' ? q.amount : ''
  postingFilter.value = q.posting_status === 'unposted' ? 'unposted' : ''
}
function syncFiltersToUrl() {
  if (suppressUrlSync) return
  const q: Record<string, string> = {}
  if (yearFilter.value !== '') q.year = String(yearFilter.value)
  if (monthFilter.value !== '') q.month = String(monthFilter.value)
  if (accountFilter.value) q.account = accountFilter.value
  if (bankCodeFilter.value) q.bank = bankCodeFilter.value
  if (counterpartyAccountFilter.value) q.counterparty_account = counterpartyAccountFilter.value
  if (clientFilter.value !== '') q.client_id = String(clientFilter.value)
  if (amountFilter.value !== '') q.amount = amountFilter.value
  if (postingFilter.value) q.posting_status = postingFilter.value
  router.replace({ query: q })
}

let filterTimer: ReturnType<typeof setTimeout> | null = null
watch([yearFilter, monthFilter, accountFilter, bankCodeFilter, counterpartyAccountFilter, clientFilter, amountFilter, postingFilter], () => {
  page.value = 1
  syncFiltersToUrl()
  if (filterTimer) clearTimeout(filterTimer)
  filterTimer = setTimeout(load, 250)
})
// Vyčištění roku (vše) zruší i měsíční filtr (měsíc dává smysl jen ve zvoleném roce).
watch(yearFilter, (y) => { if (y === '') monthFilter.value = '' })

// Reset filtrů při kliku na menu (route.query je prázdná).
watch(() => route.query, (newQ) => {
  if (Object.keys(newQ).length === 0) {
    suppressUrlSync = true
    yearFilter.value = ''
    monthFilter.value = ''
    accountFilter.value = ''
    bankCodeFilter.value = ''
    counterpartyAccountFilter.value = ''
    clientFilter.value = ''
    amountFilter.value = ''
    postingFilter.value = ''
    page.value = 1
    setTimeout(() => { suppressUrlSync = false }, 0)
  }
})

onMounted(async () => {
  if (Object.keys(route.query).length === 0 && await saved.applyDefaultIfAny()) return
  loadFiltersFromQuery(route.query)
  load()
})

// E-mailová avíza jsou měsíční agregát (statement_date = 1. den měsíce), proto
// u nich nedává smysl ukazovat konkrétní datum — zobrazíme název měsíce
// (sdílený `monthLabel` níže přijímá 'YYYY-MM').
function statementDateLabel(s: BankStatement): string {
  return s.source === 'email_notice' || s.source === 'idoklad'
    ? monthLabel((s.statement_date ?? '').slice(0, 7))
    : formatDate(s.statement_date)
}

// Avízo převzaté oficiálním výpisem je vyřešené: jeho pohyb už nese výpis.
function resolvedCount(s: BankStatement): number {
  return s.matched_count + (s.non_invoice_count ?? 0) + (s.superseded_count ?? 0)
}

function isNoticeStatement(s: BankStatement): boolean {
  return s.source === 'email_notice' || s.source === 'idoklad'
}

// Avízový výpis smaže stejně jako backend každý s bankou k zápisu (ne klient); dokud
// na něm visí spárovaná položka, backend smazání odmítne, proto je tlačítko neaktivní.
function canDeleteStatement(s: BankStatement): boolean {
  if (s.api_month) return false
  return isNoticeStatement(s) ? !authStore.isClientRole && authStore.canWrite('bank') : isAdmin.value
}

function deleteBlocked(s: BankStatement): boolean {
  return isNoticeStatement(s) && s.matched_count > 0
}

function isFullyResolved(s: BankStatement): boolean {
  return resolvedCount(s) + (s.ignored_count ?? 0) >= s.transaction_count
}

// Seskupení výpisů po měsících (YYYY-MM z statement_date), zachová pořadí ze
// serveru. Tabulka i karty se opticky rozdělí měsíčními hlavičkami.
function monthLabel(ym: string): string {
  if (!ym) return '—'
  const d = new Date(ym + '-01T00:00:00')
  if (isNaN(d.getTime())) return ym
  const s = d.toLocaleDateString(locale.value === 'en' ? 'en-US' : 'cs-CZ', { month: 'long', year: 'numeric' })
  return s.charAt(0).toUpperCase() + s.slice(1)
}
const groupedStatements = computed(() => {
  const map = new Map<string, BankStatement[]>()
  for (const s of statements.value) {
    const ym = (s.statement_date ?? '').slice(0, 7)
    if (!map.has(ym)) map.set(ym, [])
    map.get(ym)!.push(s)
  }
  return [...map.entries()].map(([month, items]) => ({ month, label: monthLabel(month), items }))
})

async function onDelete(s: BankStatement, ev: MouseEvent) {
  ev.stopPropagation()
  if (!confirm(t('bank.delete_confirm', { name: s.file_name }))) return
  try {
    await bankApi.delete(s.id)
    toast.success(t('bank.delete_done'))
    await load()
  } catch (e) {
    toast.error(apiErrorMessage(e, t('bank.delete_failed')))
  }
}

// Stažení jde přes axios, aby nesl hlavičku X-Supplier-Id. Holý <a href> ji nepošle
// a server by u výpisu jiné než výchozí firmy vrátil not_found.
// Telefon: karta výpisu bez názvu souboru, stažení GPC/PDF i smazání v „…"
// (smazání tak nikdy nesedí hned vedle stahování).
const isPhone = useIsPhone()
function phoneStatementActions(s: BankStatement): RowAction[] {
  const gpcUrl = statementGpcUrl(s)
  return [
    {
      key: 'gpc', label: t('bank.download_gpc'), icon: 'download', variant: 'neutral',
      run: () => downloadStatementFile(gpcUrl, 'vypis.gpc'),
      show: statementHasGpc(s), disabled: !gpcUrl, disabledReason: gpcUrl ? undefined : t(statementGpcTitle(s)),
    },
    {
      key: 'pdf', label: t('bank.download_pdf'), icon: 'download', variant: 'neutral',
      run: () => downloadStatementFile(bankApi.pdfUrl(s.id), 'vypis.pdf'),
      show: s.has_pdf,
    },
    {
      key: 'delete', label: t('bank.delete'), icon: 'trash', variant: 'danger',
      run: () => onDelete(s, new MouseEvent('click')),
      show: canDeleteStatement(s), disabled: deleteBlocked(s),
      disabledReason: deleteBlocked(s) ? t('bank.statement_delete_has_matches') : undefined,
    },
  ]
}

async function downloadStatementFile(url: string | undefined, fallbackName: string) {
  if (!url) return
  try {
    await downloadApiFile(url, fallbackName)
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

// Jeden vstup pro GPC/ABO i PDF — rozhoduje se PER SOUBOR podle přípony (uživatel
// může naráz vybrat mix obojího), backend endpointy zůstávají oddělené (GPC parser
// vs bank-specifický PDF parser — Creditas/ČSOB/KB/Raiffeisenbank, viz BankStatementPdfParserRegistry).
const ignorePreview = ref<(IgnoreNoticePreview & { fileName: string }) | null>(null)
const ignoreSelected = ref<number[]>([])
const allIgnoreSelected = computed(() => !!ignorePreview.value?.candidates.length
  && ignorePreview.value.candidates.every(candidate => ignoreSelected.value.includes(candidate.index)))

function toggleAllIgnoreSelected() {
  ignoreSelected.value = allIgnoreSelected.value ? [] : (ignorePreview.value?.candidates.map(candidate => candidate.index) ?? [])
}

let ignoreResolver: ((decision: IgnoreNoticeDecision | null) => void) | null = null
let disposed = false

function finishIgnorePreview(decision: IgnoreNoticeDecision | null) {
  ignorePreview.value = null
  ignoreResolver?.(decision)
  ignoreResolver = null
}

function confirmIgnorePreview() {
  if (!ignorePreview.value) return
  finishIgnorePreview({ fingerprint: ignorePreview.value.fingerprint, selected: [...ignoreSelected.value] })
}

onBeforeUnmount(() => {
  disposed = true
  finishIgnorePreview(null)
  cancelAmbiguity()
  cancelReconciliation()
})

async function uploadStatementFile(file: File): Promise<ImportResult | null> {
  const isPdf = file.name.toLowerCase().endsWith('.pdf')
  let accountId: number | undefined
  let reconciliationConfirmations: string[] = []
  let accountPrompted = false
  let decision: IgnoreNoticeDecision | undefined

  while (!disposed) {
    try {
      return isPdf
        ? await bankApi.importPdf(file, accountId, decision)
        : await bankApi.upload(file, accountId, reconciliationConfirmations, decision)
    } catch (e) {
      const accounts = ambiguousCandidates(e)
      if (accounts && !accountPrompted) {
        accountPrompted = true
        const selected = await askForAccount(file.name, accounts)
        if (selected === null) return null
        accountId = selected
        continue
      }

      const reconciliations = isPdf ? [] : bankReconciliationCandidates(e)
      if (reconciliations.some(candidate => !reconciliationConfirmations.includes(candidate.confirmation_key))) {
        const confirmed = await askForReconciliation(file.name, reconciliations)
        if (confirmed === null) return null
        reconciliationConfirmations = [...new Set([...reconciliationConfirmations, ...confirmed])]
        continue
      }

      const data = (e as AxiosError<{ error?: IgnoreNoticePreview & { code?: string } }>).response?.data?.error
      if (data?.code !== 'ignored_notices_confirmation' || !Array.isArray(data.candidates)) throw e
      if (disposed) return null
      ignoreSelected.value = []
      ignorePreview.value = { ...data, fileName: file.name }
      const selected = await new Promise<IgnoreNoticeDecision | null>(resolve => { ignoreResolver = resolve })
      if (selected === null) return null
      decision = selected
    }
  }
  return null
}

async function onFileSelected(e: Event) {
  const input = e.target as HTMLInputElement
  const files = Array.from(input.files ?? [])
  if (files.length === 0) return

  uploading.value = true
  error.value = ''
  lastResult.value = null

  // Backend přijímá jeden soubor per request — pro batch upload jen sekvenčně
  // iterujeme. Sekvenčně (ne paralelně) kvůli `bank_statements.file_hash` dedup:
  // pokud user nahrál stejný soubor 2× v jednom dropu, druhý vrátí
  // `duplicate=true` až po commitu prvního. Sumarizovaný report v toast / banneru.
  let okCount = 0
  let duplicateCount = 0
  let errorCount = 0
  const errors: string[] = []
  let lastNonDuplicate: ImportResult | null = null

  const results: ImportResult[] = []
  for (const file of files) {
    if (disposed) break
    try {
      const result = await uploadStatementFile(file)
      if (result !== null) results.push(result)
    } catch (e) {
      errorCount++
      errors.push(`${file.name}: ${apiErrorMessage(e)}`)
    }
  }
  if (disposed) return
  // #19: `duplicate=true` = celý soubor (file_hash) je znovunahraný — očekávaná
  // duplicita, klidně jen do `duplicateCount` v souhrnu/banneru. Naproti tomu `warnings`
  // s kódem transactions_skipped_as_duplicate znamená JINAK NOVÝ výpis, u kterého
  // se ale část pohybů shodovala s už evidovanými a nezaložila se — to je podezřelé
  // (typicky se to stane u tiše zahozených pohybů, viz oprava 6d09abe6) a nesmí to
  // zůstat jen v odpovědi API / activity_logu.
  let attachedCount = 0
  let skippedDuplicateCount = 0
  let skippedMigratedCount = 0
  // Výpis je uložený, ale zpracování pohybů spadlo: uživatel to musí vědět hned,
  // opakované nahrání téhož souboru už pohyby nezpracuje.
  let processingFailedCount = 0
  for (const r of results) {
    if (r.duplicate) duplicateCount++
    else {
      if (r.attached_to_existing) { attachedCount++; lastNonDuplicate = r }
      else { okCount++; lastNonDuplicate = r }
      for (const w of r.warnings ?? []) {
        if (w.code === 'transactions_skipped_as_duplicate') skippedDuplicateCount += w.skipped ?? 0
        if (w.code === 'transactions_skipped_as_migrated') skippedMigratedCount += w.skipped ?? 0
        if (w.code === 'booking_dates_corrected' || w.code === 'booking_date_held') {
          const items = (w.items ?? []).map(i => t('bank.warning.booking_date_item', {
            amount: formatMoney(i.amount, i.currency), from: formatDate(i.from), to: formatDate(i.to),
          })).join(', ')
          if (w.code === 'booking_dates_corrected') toast.info(t('bank.warning.booking_dates_corrected', { items }))
          else toast.warning(t('bank.warning.booking_date_held', { items, reason: w.reason ?? '' }))
        }
      }
      if (r.processing_failed) processingFailedCount++
    }
  }
  if (processingFailedCount > 0) {
    toast.warning(files.length === 1
      ? t('bank.warning.processing_failed')
      : t('bank.warning.processing_failed_batch', { count: processingFailedCount }))
  }

  const transferred = results.reduce((sum, r) => sum + (r.ignored_transferred ?? 0), 0)
  if (transferred > 0) toast.success(t('bank.ignore_transfer.done', { count: transferred }))
  // Výpisy k účtům jiných firem uživatele se naimportovaly do nich, v tomto seznamu nejsou.
  const elsewhere = results.filter(r => r.target_supplier_id)
  if (elsewhere.length > 0) {
    const companies = [...new Set(elsewhere.map(r => r.target_supplier_name).filter(Boolean))].join(', ')
    toast.info(t('bank.imported_to_other_company', { n: elsewhere.length, companies }))
  }
  await load()

  // Single-file mode: zachovat původní UX (redirect na detail nové faktury)
  if (files.length === 1 && lastNonDuplicate) {
    lastResult.value = lastNonDuplicate
    // PDF k už existujícímu (GPC) výpisu se jen přiložilo — dej to najevo, ať to
    // uživatel nečte jako „import se nepovedl, transakcí je nula".
    if (attachedCount > 0) toast.success(t('bank.pdf_attached_to_existing'))
    const skippedWarning = lastNonDuplicate.warnings?.find(w => w.code === 'transactions_skipped_as_duplicate')
    if (skippedWarning) {
      toast.warning(t('bank.warning.transactions_skipped_as_duplicate', {
        parsed: skippedWarning.parsed ?? lastNonDuplicate.parsed_transactions ?? 0,
        inserted: skippedWarning.inserted ?? lastNonDuplicate.transactions,
        skipped: skippedWarning.skipped ?? lastNonDuplicate.skipped_duplicates ?? 0,
      }))
    }
    const migrated = lastNonDuplicate.warnings?.find(w => w.code === 'transactions_skipped_as_migrated')
    if (migrated) {
      toast.warning(t('bank.warning.transactions_skipped_as_migrated', {
        skipped: migrated.skipped ?? 0,
        since: formatDate(migrated.since ?? ''),
        until: formatDate(migrated.until ?? ''),
      }))
    }
    const rebased = lastNonDuplicate.warnings?.find(w => w.code === 'imported_balances_rebased'
      || w.code === 'imported_balances_rebase_held' || w.code === 'imported_balances_rebase_mixed')
    if (rebased) {
      const currency = rebased.currency ?? 'CZK'
      toast.warning(t(`bank.warning.${rebased.code}`, {
        statements: rebased.statements ?? 0,
        shift: formatMoney(rebased.shift ?? 0, currency),
        opening: formatMoney(rebased.opening ?? 0, currency),
        sources: (rebased.sources ?? []).join(', '),
      }))
    }
    router.push(`/bank/${lastNonDuplicate.statement_id}`)
  } else {
    // Batch mode: souhrnný report — počet přeskočených duplicit se do jednořádkového
    // souhrnu NEmíchá (bylo by to zase tiché), jde jako samostatné varování.
    if (errorCount > 0) {
      error.value = t('bank.upload_batch_error', { ok: okCount, dup: duplicateCount, err: errorCount })
        + (errors.length > 0 ? '\n' + errors.slice(0, 5).join('\n') : '')
    } else if (okCount > 0 || duplicateCount > 0 || attachedCount > 0) {
      toast.success(
        t('bank.upload_batch_done', { ok: okCount, dup: duplicateCount })
        + (attachedCount > 0 ? ' ' + t('bank.upload_batch_attached', { n: attachedCount }) : ''),
      )
    }
    if (skippedDuplicateCount > 0) {
      toast.warning(t('bank.warning.transactions_skipped_as_duplicate_batch', { count: skippedDuplicateCount }))
    }
    if (skippedMigratedCount > 0) {
      toast.warning(t('bank.warning.transactions_skipped_as_migrated_batch', { count: skippedMigratedCount }))
    }
  }

  uploading.value = false
  if (input) input.value = ''
}
useWindowRefresh(() => load(),
  () => !uploading.value && !scanning.value && !ambiguityModal.value && !reconciliationModal.value)
</script>

<template>
  <div>
    <div class="flex items-center justify-between mb-4">
      <div v-if="!embedded">
        <h1 class="text-2xl font-semibold">{{ t('bank.title') }}</h1>
        <p class="text-sm text-neutral-500 mt-0.5">{{ t('bank.subtitle') }}</p>
      </div>
      <div class="flex flex-wrap items-center gap-2 ml-auto">
        <button v-if="!authStore.isClientRole && authStore.canWrite('bank.import') && scanConfigured" @click="onScan" :disabled="scanning"
          :class="btnOutline('neutral')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
          {{ scanning ? '…' : t('bank.scan_folder') }}
        </button>
        <label v-if="authStore.canWrite('bank.import') && (!authStore.isClientRole || (authStore.canWrite('invoices.mark_paid') && authStore.canWrite('purchase_invoices.transition')))" :class="btnFilled('primary')" :title="t('bank.upload_hint')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.upload" /></svg>
          {{ uploading ? '…' : t('bank.upload_gpc') }}
          <input type="file" accept=".gpc,.txt,.pdf,*/*" multiple :disabled="uploading" class="hidden" @change="onFileSelected" />
        </label>
      </div>
    </div>

    <!-- Řádek pohledů. Bez jediného uloženého pohledu se nevykresluje vůbec —
         osamocené „Vše" nad seznamem nic neříká a jen ubírá výšku. -->
    <div
      v-if="saved.filters.value.length"
      role="tablist"
      :aria-label="t('common.saved_views')"
      class="mb-3 flex items-center gap-1.5 overflow-x-auto pb-1"
    >
      <button
        type="button"
        role="tab"
        :aria-selected="saved.activeId.value === null"
        @click="saved.clearActive()"
        class="cursor-pointer shrink-0 h-8 px-3 inline-flex items-center rounded-full border text-sm transition-colors"
        :class="saved.activeId.value === null
          ? 'border-primary-300 bg-primary-50 text-primary-700 font-medium'
          : 'border-neutral-200 text-neutral-600 hover:bg-neutral-50'"
      >{{ t('common.saved_view_all') }}</button>

      <button
        v-for="f in saved.filters.value"
        :key="f.id"
        type="button"
        role="tab"
        :aria-selected="saved.activeId.value === f.id"
        :title="saved.activeId.value === f.id ? t('common.saved_view_clear') : f.name"
        @click="onViewClick(f)"
        class="cursor-pointer shrink-0 max-w-56 h-8 px-3 inline-flex items-center gap-1.5 rounded-full border text-sm transition-colors"
        :class="saved.activeId.value === f.id
          ? 'border-primary-300 bg-primary-50 text-primary-700 font-medium'
          : 'border-neutral-200 text-neutral-600 hover:bg-neutral-50'"
      >
        <span class="shrink-0 w-1.5 h-1.5 rounded-full" :class="viewDotClass(f)" aria-hidden="true"></span>
        <span class="truncate">{{ f.name }}</span>
      </button>
    </div>

    <!-- Filtry hlaviček výpisů + hledání v transakcích -->
    <FilterBar
      :active-count="activeFilterCount"
      collapsible
      :chips="filterChips"
      @clear="clearFilter"
      @clear-all="resetFilters"
    >
      <template #primary>
        <div class="relative flex-1 min-w-56">
          <svg class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-neutral-400"
            fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11a6 6 0 1 1-12 0 6 6 0 0 1 12 0z" />
          </svg>
          <input v-model.trim="counterpartyAccountFilter" type="search"
            :placeholder="t('bank.search_counterparty_account')"
            class="w-full h-9 pl-9 pr-3 border border-neutral-300 rounded-md bg-surface text-sm" />
        </div>
      </template>
      <select v-model="yearFilter"
        class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
        <option value="">{{ t('bank.all_years') }}</option>
        <option v-for="y in yearOptions" :key="y" :value="y">{{ y }}</option>
      </select>
      <select v-model="monthFilter" :disabled="yearFilter === ''"
        class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm disabled:opacity-50"
        :title="t('bank.month_filter')">
        <option :value="''">{{ t('bank.all_months') }}</option>
        <option v-for="(label, i) in monthOptions" :key="i + 1" :value="i + 1">{{ label }}</option>
      </select>
      <select v-if="accounts.length > 1" v-model="accountFilterKey"
        class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm" :title="t('bank.own_account_filter')">
        <option value="">{{ t('bank.all_own_accounts') }}</option>
        <option
          v-for="a in accounts"
          :key="`${a.account_number}|${a.bank_code ?? ''}`"
          :value="`${a.account_number}|${a.bank_code ?? ''}`"
        >{{ accountLabel(a) }}</option>
      </select>
      <SearchableSelect
        v-if="!authStore.isClientRole || authStore.canRead('clients')"
        v-model="counterpartySelection"
        class="w-64 max-w-full"
        remote
        :options="counterpartyOptions"
        :selected-option="selectedCounterpartyOption"
        :loading="counterpartiesLoading"
        :truncated="counterpartiesTotal > counterparties.length"
        :truncated-label="t('common.loaded_count', { loaded: counterparties.length, total: counterpartiesTotal })"
        :placeholder="t('bank.all_counterparties')"
        :aria-label="t('bank.all_counterparties')"
        :no-results-label="t('common.no_results')"
        :loading-label="t('common.loading')"
        :clear-label="t('common.bulk_clear')"
        @search="searchCounterparties"
      />
      <input v-model.trim="amountFilter" type="number" step="0.01"
        :placeholder="t('bank.search_amount')" :title="t('bank.search_amount_hint')"
        class="h-9 w-36 px-3 border border-neutral-300 rounded-md bg-surface text-sm" />
      <select v-if="isDoubleEntry" v-model="postingFilter"
        class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
        <option value="">{{ t('bank.posting_filter_all_statements') }}</option>
        <option value="unposted">{{ t('bank.posting_filter_unposted_statements') }}</option>
      </select>
      <template #actions>
        <SavedFiltersMenu :ctrl="saved" />
        <button v-if="filtersActive" type="button" @click="resetFilters" :class="btnOutline('neutral')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
          {{ t('bank.reset_filters') }}
        </button>
      </template>
    </FilterBar>

    <div v-if="lastResult" class="rounded-md px-4 py-2 text-sm mb-4"
      :class="lastResult.duplicate ? 'bg-warning-50 border border-warning-500/40 text-warning-600' : 'bg-success-50 border border-success-500/40 text-success-600'">
      <span v-if="lastResult.duplicate">{{ t('bank.import_duplicate', { id: lastResult.statement_id }) }}</span>
      <span v-else>{{ t('bank.import_done', { transactions: lastResult.transactions, matched: lastResult.matched }) }}</span>
    </div>

    <div v-if="error" class="rounded-md px-4 py-2 text-sm mb-4 bg-danger-50 border border-danger-500/40 text-danger-500">
      {{ error }}
    </div>

    <div v-if="processingFailedStatements > 0" role="alert" data-testid="statements-processing-failed"
      class="mb-4 flex items-start gap-2 rounded-lg border border-warning-200 bg-warning-50 px-4 py-2.5 text-sm text-warning-800">
      <svg class="w-4 h-4 shrink-0 mt-0.5 text-warning-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" /></svg>
      <span>{{ t('bank.processing_failed_summary', { count: processingFailedStatements }) }}</span>
    </div>

    <div v-if="loading" class="text-center text-neutral-500 py-12 text-sm">{{ t('common.loading') }}</div>

    <EmptyState v-else-if="!statements.length && filtersActive" boxed variant="filtered"
      :title="t('bank.no_data_filtered')" :cta="t('common.empty_state.clear_filters')" @action="resetFilters" />

    <EmptyState v-else-if="!statements.length" boxed icon="doc" :title="t('bank.no_data')" />

    <div v-else class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
      <!-- Desktop: tabulka -->
      <div class="hidden md:block overflow-x-auto">
      <table class="w-full text-sm table-sticky-first">
        <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
          <tr>
            <th class="px-3 py-2 text-left font-medium">Datum</th>
            <th class="px-3 py-2 text-left font-medium">{{ t('bank.account') }}</th>
            <th class="px-3 py-2 text-left font-medium">{{ t('bank.currency') }}</th>
            <th class="px-3 py-2 text-left font-medium">Soubor</th>
            <th class="px-3 py-2 text-right font-medium">{{ t('bank.balance') }}</th>
            <th class="px-3 py-2 text-center font-medium">Transakce</th>
            <th class="px-3 py-2 text-center font-medium">{{ t('bank.unposted') }}</th>
            <th class="px-3 py-2 text-center font-medium">{{ t('bank.matched') }}</th>
            <th class="px-3 py-2 text-right font-medium"></th>
          </tr>
        </thead>
        <tbody v-for="group in groupedStatements" :key="group.month" class="divide-y divide-neutral-100">
          <tr class="bg-neutral-50/80 border-t border-neutral-200">
            <td colspan="9" class="px-3 py-1.5 text-xs font-semibold text-neutral-600 tracking-wide">
              {{ group.label }}
              <span class="font-normal text-neutral-400 ml-1">({{ group.items.length }})</span>
            </td>
          </tr>
          <tr v-for="s in group.items" :key="s.id" @click="router.push(`/bank/${s.id}`)" class="cursor-pointer hover:bg-neutral-50">
            <td class="px-3 py-2">
              <span class="inline-flex flex-wrap items-center gap-1.5">
                <RouterLink class="row-link" :to="`/bank/${s.id}`" @click.stop @auxclick.stop>{{ statementDateLabel(s) }}</RouterLink>
                <span v-if="s.source === 'email_notice'" :title="t('bank.email_notice_hint')"
                  class="text-[10px] px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-500 font-medium">
                  {{ t('bank.email_notice_badge') }}
                </span>
                <span v-else-if="s.source === 'idoklad'" :title="t('bank.idoklad_source_hint')"
                  class="text-[10px] px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-500 font-medium">
                  {{ t('bank.idoklad_source_badge') }}
                </span>
                <span v-else-if="s.source === 'pdf'" :title="t('bank.pdf_source_hint')"
                  class="text-[10px] px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-500 font-medium">
                  {{ t('bank.pdf_source_badge') }}
                </span>
                <span v-if="s.statement_number" class="text-neutral-400">#{{ s.statement_number }}</span>
                <span v-if="s.processing_failed" data-testid="statement-processing-failed-badge"
                  :title="t('bank.processing_failed_badge_hint', { count: s.unprocessed_count ?? 0 })"
                  class="text-[10px] px-1.5 py-0.5 rounded bg-warning-50 text-warning-600 font-medium whitespace-nowrap">
                  {{ t('bank.processing_failed_badge') }}
                </span>
              </span>
            </td>
            <td class="px-3 py-2">
              <div class="font-mono">{{ formatAccountNumber(s.account_number, s.bank_code) }}</div>
              <div v-if="s.account_label" class="text-xs text-neutral-400 mt-0.5">{{ s.account_label }}</div>
            </td>
            <td class="px-3 py-2">
              <span v-if="s.currency" class="text-xs px-2 py-0.5 rounded bg-neutral-100 text-neutral-700 font-medium">{{ s.currency }}</span>
              <span v-else class="text-xs text-neutral-400">—</span>
            </td>
            <td class="px-3 py-2 text-xs text-neutral-600 truncate max-w-xs">{{ s.file_name }}</td>
            <td class="px-3 py-2 text-right font-mono">{{ statementClosingBalance(s) == null ? '-' : formatMoney(statementClosingBalance(s), s.currency ?? 'CZK') }}</td>
            <td class="px-3 py-2 text-center">{{ s.transaction_count }}</td>
            <td class="px-3 py-2 text-center">
              <span v-if="s.unposted_count > 0" class="text-xs px-2 py-0.5 rounded bg-warning-50 text-warning-600 font-medium">
                {{ s.unposted_count }}
              </span>
              <span v-else class="text-xs text-neutral-400">0</span>
            </td>
            <td class="px-3 py-2 text-center">
              <span class="text-xs px-2 py-0.5 rounded font-medium"
                :class="isFullyResolved(s) ? 'bg-success-50 text-success-600' : 'bg-warning-50 text-warning-600'">
                {{ resolvedCount(s) }} / {{ s.transaction_count }}
              </span>
            </td>
            <td class="px-3 py-2 text-right whitespace-nowrap">
              <div class="inline-flex flex-wrap items-center gap-1.5" @click.stop>
                <button v-if="statementHasGpc(s)" type="button" data-testid="statement-gpc"
                   @click.stop="downloadStatementFile(statementGpcUrl(s), 'vypis.gpc')"
                   :aria-disabled="!statementGpcUrl(s) || undefined" :tabindex="statementGpcUrl(s) ? undefined : -1"
                   :class="statementGpcUrl(s) ? 'cursor-pointer' : 'opacity-50 cursor-not-allowed'"
                   :title="t(statementGpcTitle(s))"
                   class="inline-flex whitespace-nowrap items-center gap-1 px-2 h-7 text-xs border border-neutral-200 text-neutral-700 hover:bg-neutral-50 rounded">
                  <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                  GPC
                </button>
                <button v-if="s.has_pdf" type="button" data-testid="statement-pdf"
                   @click.stop="downloadStatementFile(bankApi.pdfUrl(s.id), 'vypis.pdf')"
                   :title="t('bank.download_pdf')"
                   class="cursor-pointer inline-flex whitespace-nowrap items-center gap-1 px-2 h-7 text-xs border border-neutral-200 text-neutral-700 hover:bg-neutral-50 rounded">
                  <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                  PDF
                </button>
                <button v-if="canDeleteStatement(s)" type="button" data-testid="statement-delete" @click="onDelete(s, $event)"
                   :disabled="deleteBlocked(s)"
                   :title="deleteBlocked(s) ? t('bank.statement_delete_has_matches') : t('bank.delete')"
                   class="cursor-pointer inline-flex w-7 h-7 items-center justify-center text-neutral-400 hover:text-danger-500 hover:bg-danger-50 border border-transparent hover:border-danger-200 rounded disabled:opacity-50 disabled:cursor-not-allowed disabled:hover:bg-transparent disabled:hover:text-neutral-400 disabled:hover:border-transparent">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6M1 7h22M9 7V4a1 1 0 011-1h4a1 1 0 011 1v3"/></svg>
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
      </div>

      <!-- Mobile: karty seskupené po měsících -->
      <div class="md:hidden">
        <template v-for="group in groupedStatements" :key="`mg-${group.month}`">
          <div class="bg-neutral-50/80 border-t border-neutral-200 px-3 py-1.5 text-xs font-semibold text-neutral-600">
            {{ group.label }}<span class="font-normal text-neutral-400 ml-1">({{ group.items.length }})</span>
          </div>
          <div class="divide-y divide-neutral-100">
        <div v-for="s in group.items" :key="`m-${s.id}`"
          @click="router.push(`/bank/${s.id}`)"
          class="cursor-pointer hover:bg-neutral-50 px-3 py-3">
          <div class="flex items-baseline justify-between gap-2">
            <div class="font-medium text-neutral-900 flex items-center gap-1.5 flex-wrap">
              <RouterLink class="row-link" :to="`/bank/${s.id}`" @click.stop @auxclick.stop>{{ statementDateLabel(s) }}</RouterLink><span v-if="s.statement_number" class="text-neutral-400 ml-1">#{{ s.statement_number }}</span>
              <span v-if="s.source === 'email_notice'" :title="t('bank.email_notice_hint')"
                class="text-[10px] px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-500 font-medium">
                {{ t('bank.email_notice_badge') }}
              </span>
              <span v-else-if="s.source === 'idoklad'" :title="t('bank.idoklad_source_hint')"
                class="text-[10px] px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-500 font-medium">
                {{ t('bank.idoklad_source_badge') }}
              </span>
              <span v-else-if="s.source === 'pdf'" :title="t('bank.pdf_source_hint')"
                class="text-[10px] px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-500 font-medium">
                {{ t('bank.pdf_source_badge') }}
              </span>
              <span v-if="s.currency" class="text-xs px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-700 font-medium">{{ s.currency }}</span>
            </div>
            <div class="font-mono text-sm font-semibold whitespace-nowrap">{{ statementClosingBalance(s) == null ? '-' : formatMoney(statementClosingBalance(s), s.currency ?? 'CZK') }}</div>
          </div>
          <div class="font-mono text-xs text-neutral-500 mt-0.5">{{ formatAccountNumber(s.account_number, s.bank_code) }}</div>
          <div v-if="s.account_label" class="text-xs text-neutral-400">{{ s.account_label }}</div>
          <div v-if="!isPhone" class="text-xs text-neutral-500 truncate mt-0.5">{{ s.file_name }}</div>
          <div class="flex items-baseline justify-between gap-2 mt-2">
            <span class="text-xs text-neutral-500">{{ s.transaction_count }} transakcí</span>
            <span class="text-xs px-2 py-0.5 rounded font-medium whitespace-nowrap"
              :class="isFullyResolved(s) ? 'bg-success-50 text-success-600' : 'bg-warning-50 text-warning-600'">
              {{ resolvedCount(s) }} / {{ s.transaction_count }} {{ t('bank.matched') }}
            </span>
          </div>
          <div v-if="s.unposted_count > 0" class="mt-1 text-xs text-warning-600 font-medium">
            {{ t('bank.unposted_count', { count: s.unposted_count }) }}
          </div>
          <div v-if="s.processing_failed" class="mt-1 text-xs text-warning-600 font-medium">
            {{ t('bank.processing_failed_badge_hint', { count: s.unprocessed_count ?? 0 }) }}
          </div>
          <div v-if="isPhone" class="flex justify-end -mt-1 [&_button]:min-h-10 [&_button]:min-w-10" data-testid="statement-phone-actions" @click.stop>
            <RowActionsMenu :actions="phoneStatementActions(s)" :inline-count="0" />
          </div>
          <div v-else class="flex flex-wrap items-center gap-1.5 mt-2" @click.stop>
            <button v-if="statementHasGpc(s)" type="button" data-testid="statement-gpc"
               @click.stop="downloadStatementFile(statementGpcUrl(s), 'vypis.gpc')"
               :aria-disabled="!statementGpcUrl(s) || undefined" :tabindex="statementGpcUrl(s) ? undefined : -1"
               :class="statementGpcUrl(s) ? 'cursor-pointer' : 'opacity-50 cursor-not-allowed'"
               :title="t(statementGpcTitle(s))"
               class="inline-flex whitespace-nowrap items-center gap-1 px-2 h-7 text-xs border border-neutral-200 text-neutral-700 hover:bg-neutral-50 rounded">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
              GPC
            </button>
            <button v-if="s.has_pdf" type="button" data-testid="statement-pdf"
               @click.stop="downloadStatementFile(bankApi.pdfUrl(s.id), 'vypis.pdf')"
               :title="t('bank.download_pdf')"
               class="cursor-pointer inline-flex whitespace-nowrap items-center gap-1 px-2 h-7 text-xs border border-neutral-200 text-neutral-700 hover:bg-neutral-50 rounded">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
              PDF
            </button>
            <button v-if="canDeleteStatement(s)" type="button" data-testid="statement-delete-mobile" @click="onDelete(s, $event)"
               :disabled="deleteBlocked(s)"
               :title="deleteBlocked(s) ? t('bank.statement_delete_has_matches') : undefined"
               class="cursor-pointer inline-flex items-center gap-1 px-2 h-7 text-xs border border-danger-500/40 text-danger-600 hover:bg-danger-50 rounded disabled:opacity-50 disabled:cursor-not-allowed disabled:hover:bg-transparent">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6M1 7h22M9 7V4a1 1 0 011-1h4a1 1 0 011 1v3"/></svg>
              {{ t('bank.delete') }}
            </button>
          </div>
        </div>
          </div>
        </template>
      </div>
    </div>

    <nav v-if="!loading && total > perPage" class="mt-4 flex items-center justify-between gap-3 text-sm">
      <span class="text-neutral-500">{{ t('common.pagination_range', { from: rangeFrom, to: rangeTo, total }) }}</span>
      <div class="flex items-center gap-1">
        <button type="button" :disabled="page <= 1" @click="goToPage(page - 1)"
          class="cursor-pointer h-8 px-3 border border-neutral-300 rounded-md hover:bg-neutral-50 disabled:opacity-40 disabled:cursor-not-allowed">‹</button>
        <span class="px-2 text-neutral-600">{{ page }} / {{ totalPages }}</span>
        <button type="button" :disabled="page >= totalPages" @click="goToPage(page + 1)"
          class="cursor-pointer h-8 px-3 border border-neutral-300 rounded-md hover:bg-neutral-50 disabled:opacity-40 disabled:cursor-not-allowed">›</button>
      </div>
    </nav>

    <div v-if="reconciliationModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
      <div class="bg-surface border border-neutral-200 rounded-lg shadow-xl w-full max-w-3xl max-h-[90vh] overflow-y-auto p-5 space-y-4">
        <p class="font-medium break-all">{{ reconciliationModal.fileName }}</p>
        <BankReconciliationConfirmation
          :candidates="reconciliationModal.candidates"
          :busy="reconciliationBusy"
          @confirm="confirmReconciliation"
        />
        <div class="flex justify-end">
          <button type="button" :class="btnOutline('neutral')" :disabled="reconciliationBusy" data-testid="cancel-reconciliation" @click="cancelReconciliation">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" d="m6 6 12 12M6 18 18 6" /></svg>
            {{ t('common.cancel') }}
          </button>
        </div>
      </div>
    </div>

    <!-- #167: volba cílového měnového účtu u sdíleného čísla účtu. Bez click-outside. -->
    <div v-if="ambiguityModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
      <div class="bg-surface border border-neutral-200 rounded-lg shadow-xl w-full max-w-md p-5">
        <div class="flex items-start gap-3 mb-3">
          <svg class="w-5 h-5 text-primary-600 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
          <div>
            <h2 class="text-base font-semibold text-neutral-900">{{ t('bank.choose_account_title') }}</h2>
            <p class="text-sm text-neutral-500 mt-1">{{ t('bank.choose_account_hint', { file: ambiguityModal.fileName }) }}</p>
          </div>
        </div>
        <select v-model="ambiguitySelected"
          class="w-full h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm mb-4">
          <option v-for="c in ambiguityModal.candidates" :key="c.account_id" :value="c.account_id">{{ c.label }}</option>
        </select>
        <div class="flex justify-end gap-2">
          <button type="button" @click="cancelAmbiguity"
            class="cursor-pointer h-9 px-3 border border-neutral-300 text-neutral-700 hover:bg-neutral-50 text-sm font-medium rounded-md">
            {{ t('common.cancel') }}
          </button>
          <button type="button" @click="confirmAmbiguity" :disabled="ambiguitySelected === null"
            class="cursor-pointer h-9 px-3 bg-primary-600 hover:bg-primary-700 disabled:opacity-50 text-white text-sm font-medium rounded-md">
            {{ t('bank.choose_account_confirm') }}
          </button>
        </div>
      </div>
    </div>
  </div>
  <Modal v-if="ignorePreview" :title="t('bank.ignore_transfer.title')" width-class="max-w-2xl" @close="finishIgnorePreview(null)">
    <p class="font-medium mb-2 break-words">{{ ignorePreview.fileName }}</p>
    <p class="text-sm text-neutral-600 mb-4">{{ t('bank.ignore_transfer.intro') }}</p>
    <p v-if="ignorePreview.candidates.length === 0" class="text-sm mb-4">{{ t('bank.ignore_transfer.changed') }}</p>
    <label v-if="ignorePreview.candidates.length" class="flex items-center gap-3 mb-3 text-sm cursor-pointer">
      <input type="checkbox" :checked="allIgnoreSelected" :indeterminate="ignoreSelected.length > 0 && !allIgnoreSelected" @change="toggleAllIgnoreSelected" />
      <span>{{ t('common.select_all') }}</span>
    </label>
    <label v-for="candidate in ignorePreview.candidates" :key="candidate.index" class="flex gap-3 p-3 border border-neutral-200 rounded-md mb-2 cursor-pointer">
      <input v-model="ignoreSelected" type="checkbox" :value="candidate.index" class="mt-1 shrink-0" />
      <span class="min-w-0 text-sm">
        <span class="block font-medium">{{ formatMoney(candidate.amount, candidate.currency) }} · {{ candidate.counterparty || candidate.counterparty_account }}</span>
        <span class="block">{{ t('bank.ignore_transfer.dates', { statement: formatDate(candidate.posted_at), notice: formatDate(candidate.notice_date) }) }}</span>
        <span class="block text-neutral-500">{{ t(candidate.reason === 'variable_symbol' ? 'bank.ignore_transfer.by_vs' : 'bank.ignore_transfer.by_account') }}: {{ candidate.variable_symbol || candidate.counterparty_account }}</span>
        <span v-if="candidate.ignore_note" class="block whitespace-pre-wrap break-words">{{ t('bank.ignore_note_label') }}: {{ candidate.ignore_note }}</span>
      </span>
    </label>
    <template #footer>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" @click="finishIgnorePreview(null)" :class="btnOutline('neutral')" class="whitespace-nowrap"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>{{ t('common.cancel') }}</button>
        <button type="button" @click="finishIgnorePreview({ skip: true })" :class="btnOutline('neutral')" class="whitespace-nowrap"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.upload" /></svg>{{ t('bank.ignore_transfer.skip') }}</button>
        <button type="button" :disabled="ignoreSelected.length === 0" @click="confirmIgnorePreview" :class="btnFilled('primary')" class="whitespace-nowrap"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>{{ t('bank.ignore_transfer.confirm', { count: ignoreSelected.length }) }}</button>
      </div>
    </template>
  </Modal>
</template>
