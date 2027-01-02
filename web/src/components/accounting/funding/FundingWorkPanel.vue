<script setup lang="ts">
import { requestKey } from '@/utils/requestKey'
import { computed, nextTick, onActivated, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import DateInput from '@/components/ui/DateInput.vue'
import Modal from '@/components/ui/Modal.vue'
import MultiSelectFilter from '@/components/ui/MultiSelectFilter.vue'
import { formDateInput as dateInput, formInput as input, formLabel, formTextarea as textarea } from '@/components/ui/formStyles'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { formatDate, formatDateTime } from '@/composables/useFormat'
import { appIsoDate } from '@/utils/date'
import { confirmDiscardChanges } from '@/composables/useConfirmDialog'
import { useFormBaseline } from '@/composables/useUnsavedGuard'
import { fundingApi } from '@/api/nonprofitFunding'
import type { AccountingPeriod } from '@/api/accounting'
import type { FundingKind } from '@/api/nonprofitFunding'
import {
 fundingWorkApi as api, type FundingDecision, type FundingDecisions, type FundingReasonCode, type FundingWorkAllocation, type FundingWorkCandidate, type FundingWorkChoices, type FundingWorkDetail,
 type FundingWorkGroup, type FundingWorkIncome, type FundingWorkLine, type FundingWorkManualState, type FundingWorkOverview, type FundingWorkPreview, type FundingWorkSourceInput, type FundingWorkState,
} from '@/api/nonprofitFundingWork'
import { fundingCents, fundingCentsOrZero } from './fundingMoney'
import { amountText, groupDocument, groupReasons, hasShare, reviewCount, useAssessedNote, useFundingMoney } from './fundingDimensions'
import { conditionsForm, conditionsInput, type ConditionsForm } from './fundingConditions'
import { itemsForm, itemsInput, type ItemForm } from './fundingItems'
import FundingChangePreview from './FundingChangePreview.vue'
import FundingConditionsForm from './FundingConditionsForm.vue'
import FundingConditionsLabel from './FundingConditionsLabel.vue'
import FundingEligible from './FundingEligible.vue'
import FundingGroups from './FundingGroups.vue'
import FundingItemsForm from './FundingItemsForm.vue'
import FundingPackageDialog from './FundingPackageDialog.vue'
import { errorBox, loudBadge, quietBadge } from '../membership/membershipFormat'

/** Pracovní evidence čerpání (#403): zdroje období, přiřazené výnosy a náklady se stavem vazby. */
const props = defineProps<{ supplier: number; canManage: boolean }>()
const { t } = useI18n()
const money = useFundingMoney()
const assessedNote = useAssessedNote()
const assessedText = (a: NonNullable<FundingWorkDetail['assessed']>) => a.state === 'same' && a.exact === false ? 'total' : a.state === 'different' && a.cents === a.expected_cents ? 'composition' : a.state
const root = ref<HTMLElement | null>(null)
const periods = ref<AccountingPeriod[]>([]), period = ref(0)
const overview = ref<FundingWorkOverview | null>(null), detail = ref<FundingWorkDetail | null>(null), selected = ref(0), detailPage = ref(1)
const busy = ref(false), error = ref(''), notice = ref('')
/** Cizí změna zastavila uložení. Další načítání zprávu nesmaže, jinak by úprava vypadala uložená. */
const conflict = ref('')
const alertText = computed(() => [conflict.value, error.value].filter(Boolean).join(' '))
let alive = true, generation = 0, held = false, missed = false, mounted = false

const editable = computed(() => props.canManage && !!overview.value?.editable)
const detailEditable = computed(() => props.canManage && !!detail.value?.editable)
function range(from: string, to: string) { return `${formatDate(from)} – ${formatDate(to)}` }
function lineLabel(line: FundingWorkLine) { return [formatDate(line.date), line.document_no, line.account_code, money(line.amount_cents)].filter(Boolean).join(' · ') }
function stateClass(state: FundingWorkState) { return state === 'ok' ? quietBadge('success') : loudBadge('warning') }
/** Karta sekce jako detail člena (MembershipMemberDetail): světlý rámeček, stín, nadpis malými verzálkami. */
const card = 'rounded-lg border border-neutral-200 bg-surface shadow-sm'
const cardTitle = 'px-5 pb-2 pt-4 text-sm font-semibold uppercase tracking-wide text-neutral-500'
const th = 'whitespace-nowrap px-4 py-2 text-left font-medium'
const thRight = 'whitespace-nowrap px-4 py-2 text-right font-medium'
interface ApiFailure { code?: string; message?: string; unresolved_cents?: number; capacity_cents?: number; current?: FundingWorkManualState; document_key?: string; account_id?: number }
/** Poslední chyba serveru i s údaji, podle kterých se dialog rozhoduje dál. */
let failure: ApiFailure = {}
function message(e: unknown) {
 const response = (e as { response?: { status?: number; data?: { error?: ApiFailure } } }).response
 failure = response?.data?.error || {}
 const code = failure.code
 if (code === 'funding_work_version_conflict') return t('nonprofitFunding.work.stale')
 if (code === 'funding_work_busy') return t('nonprofitFunding.work.busy')
 return response?.data?.error?.message || t('nonprofitFunding.error')
}

/** Poslední zápis skončil bez jasné odpovědi, mohl se uložit. */
let unclear = false

/**
 * Novější požadavek zahodí odpověď staršího. Zápis (`hold`) předběhnout nejde: jeho výsledek se musí zpracovat,
 * jinak by okno zůstalo otevřené a další uložení by záznam založilo podruhé.
 */
async function run<T>(work: () => Promise<T>, done?: (result: T) => void, hold = false): Promise<boolean> {
 if (held) return false
 held = hold
 const ticket = ++generation; busy.value = true; error.value = ''; failure = {}; unclear = false
 try {
  const result = await work()
  if (!alive || ticket !== generation) return false
  done?.(result)
  return true
 } catch (e) {
  if (alive && ticket === generation) {
   error.value = message(e)
   // Zápis bez odpovědi serveru (i chyba 5xx aplikace nebo proxy) mohl proběhnout, zavření okna proto načte aktuální stav.
   unclear = hold && ((e as { response?: { status?: number } }).response?.status ?? 500) >= 500
   if (unclear || failure.code === 'funding_work_idempotency_conflict') missed = true
  }
  return false
 } finally { if (alive && ticket === generation) { busy.value = false; held = false } }
}

async function loadPeriods() {
 await run(() => fundingApi.periods(props.supplier), list => {
  periods.value = list
  if (!list.some(p => p.id === period.value)) period.value = list.find(p => p.starts_on <= appIsoDate() && p.ends_on >= appIsoDate())?.id || list.find(p => p.status === 'open' || p.status === 'closing')?.id || list[0]?.id || 0
 })
}
async function loadOverview() {
 stopTotals()
 if (!period.value) { overview.value = null; return }
 const target = period.value
 const loaded = await run(() => api.overview(props.supplier, target), data => { if (period.value === target) { overview.value = data; createdShown(data) } })
 if (loaded && !selected.value && period.value === target) void loadTotals()
}

// Náklady zdrojů z dimenzí se k přehledu dočítají po dávkách; řádky zdrojů jsou vidět hned.
const failedTotals = ref<number[]>([]), counting = ref(false)
let totalsRun = 0
const dimensioned = computed(() => (overview.value?.sources || []).filter(s => s.totals.dimension !== undefined))
const pendingTotals = computed(() => dimensioned.value.filter(s => s.costs_pending && !failedTotals.value.includes(s.id)))
const counted = computed(() => dimensioned.value.filter(s => !s.costs_pending).length)
function stopTotals() { ++totalsRun; counting.value = false; failedTotals.value = [] }
async function loadTotals() {
 const ticket = ++totalsRun, target = period.value, size = overview.value?.totals_batch || 10
 failedTotals.value = []
 counting.value = pendingTotals.value.length > 0
 let changed = false
 while (pendingTotals.value.length) {
  const ids = pendingTotals.value.slice(0, size).map(s => s.id)
  try {
   const data = await api.totals(props.supplier, target, ids)
   if (!alive || ticket !== totalsRun || !overview.value) return
   const rows = new Map(data.sources.map(s => [s.id, s]))
   overview.value = { ...overview.value, sources: overview.value.sources.map(s => {
    const row = rows.get(s.id)
    if (!row) return s
    changed ||= row.row_version !== s.row_version
    return { ...s, totals: row.totals, costs_pending: false }
   }) }
   // Zdroj, který dávka nevrátila, by se jinak četl pořád dokola.
   failedTotals.value = [...failedTotals.value, ...ids.filter(id => !rows.has(id))]
  } catch {
   if (!alive || ticket !== totalsRun) return
   failedTotals.value = [...failedTotals.value, ...ids]
  }
 }
 counting.value = false
 // Zdroj mezitím někdo upravil: název a stav se načtou znovu, částky už jsou aktuální.
 if (changed && held) missed = true
 else if (changed) await run(() => api.overview(props.supplier, target), data => {
  if (ticket !== totalsRun || period.value !== target) return
  const known = new Map((overview.value?.sources || []).map(s => [s.id, s]))
  overview.value = { ...data, sources: data.sources.map(s => s.costs_pending && known.get(s.id)?.costs_pending === false ? { ...s, totals: known.get(s.id)!.totals, costs_pending: false } : s) }
 })
}
/** Částka z dimenzí v přehledu: než se dočte, text místo čísla. */
function pendingText(s: { id: number; costs_pending?: boolean }) { return !s.costs_pending ? '' : failedTotals.value.includes(s.id) ? '—' : t('nonprofitFunding.dim.counting') }

/** Zpráva o cizí změně po pozdějším úspěšném načtení. */
function stateLoaded() { if (conflict.value === t('nonprofitFunding.work.staleNotLoaded')) conflict.value = t('nonprofitFunding.work.stale') }
async function loadDetail(hold = false): Promise<boolean> {
 const ticket = ++costsRun
 if (!selected.value || !period.value) { detail.value = null; return false }
 const target = selected.value, page = detailPage.value
 const ok = await run(() => api.detail(props.supplier, period.value, target, page, false), data => {
  if (selected.value !== target) return
  show(data); stateLoaded()
 }, hold)
 // Rozběhnutý výpočet nákladů se zahodil a nový nezačal; bez tlačítka k opakování by čekání neskončilo.
 if (!ok && alive && ticket === costsRun && costs.value === 'loading') { costs.value = 'failed'; costsError.value = '' }
 if (!ok && alive && ticket === costsRun && detail.value?.assessed_pending) assessedFailed.value = true
 return ok
}
function show(data: FundingWorkDetail) { detail.value = data; costs.value = 'idle'; if (data.costs_pending) void loadCosts(); else if (data.assessed_pending) void loadAssessed() }

// Náklady z dimenzí druhým požadavkem; zbytek detailu jde mezitím číst i upravovat.
const costs = ref<'idle' | 'loading' | 'failed'>('idle'), costsError = ref('')
let costsRun = 0
const fromDimensions = computed(() => detail.value?.totals.dimension !== undefined)
async function loadCosts(): Promise<boolean> {
 const ticket = ++costsRun, target = selected.value
 costs.value = 'loading'; costsError.value = ''
 try {
  const data = await api.detail(props.supplier, period.value, target, detailPage.value)
  if (!alive || ticket !== costsRun || selected.value !== target) return false
  detail.value = data; costs.value = 'idle'; stateLoaded()
  return true
 } catch (e) {
  if (alive && ticket === costsRun) { costs.value = 'failed'; costsError.value = message(e) }
  return false
 }
}
/** Srovnání s posouzením J6 u zdroje s vazbami druhým požadavkem; zbytek detailu jde mezitím číst i upravovat. */
const assessedFailed = ref(false)
async function loadAssessed() {
 const ticket = ++costsRun, target = selected.value
 assessedFailed.value = false
 try {
  // Zobrazená stránka vazeb; po nepovedeném stránkování je `detailPage` o jednu jinde.
  const data = await api.detail(props.supplier, period.value, target, detail.value?.allocations_page || detailPage.value)
  if (alive && ticket === costsRun && selected.value === target) { detail.value = data; stateLoaded() }
 } catch { if (alive && ticket === costsRun) assessedFailed.value = true }
}
const costsText = computed(() => costs.value === 'failed' ? '—' : t('nonprofitFunding.dim.countingCosts'))
function allocationsPage(delta: number) { detailPage.value = Math.max(1, (detail.value?.allocations_page || detailPage.value) + delta); void (fromDimensions.value ? loadCosts() : loadDetail()) }
/** Od důvodu v souhrnu k prvnímu dokladu, kterého se týká, i na dalších stránkách. */
async function showReason(code: FundingReasonCode) {
 if (code === 'value_unavailable' || code === 'value_outside_branch') { if (detailEditable.value) await editSource(); return }
 if (code === 'income_review') { root.value?.querySelector('[data-section="work-incomes-card"]')?.scrollIntoView({ behavior: 'smooth' }); return }
 if (code === 'cost_review') { root.value?.querySelector('[data-section="work-costs-card"]')?.scrollIntoView({ behavior: 'smooth' }); return }
 const find = () => detail.value?.groups?.find(g => groupReasons(g).some(r => r.code === code))
 if (!find() && detailPage.value !== 1) { detailPage.value = 1; if (!await loadCosts()) return }
 while (!find()) {
  if (!detail.value?.groups_more) return
  ++detailPage.value
  if (!await loadCosts()) return
 }
 const key = find()!.key
 await nextTick()
 const rows = [...root.value?.querySelectorAll<HTMLElement>('[data-group]') || []].filter(el => el.dataset.group === key)
 const row = rows.find(el => el.offsetParent !== null) || rows[0]
 row?.focus({ preventScroll: true })
 row?.scrollIntoView({ behavior: 'smooth', block: 'center' })
}
async function reload() {
 // Po úspěšném zápisu jsou data nová, po neúspěšném se načtou se zavřením okna.
 missed = held
 if (held) return
 const before = period.value
 await loadPeriods()
 // Změnu období obslouží watch(period); jinak by se přehled stahoval dvakrát.
 if (period.value !== before) return
 await loadOverview()
 if (maybeCreated) missed = true
 if (selected.value) await loadDetail()
}
function open(id: number) { conflict.value = ''; stopTotals(); detail.value = null; selected.value = id; detailPage.value = 1; notice.value = ''; void loadDetail() }
function back() { conflict.value = ''; ++costsRun; selected.value = 0; detail.value = null; void loadOverview() }
function applied(data: FundingWorkDetail, text: string) {
 ++costsRun; selected.value = data.source.id; notice.value = text; missed = false; resetDialog(); dialog.value = null
 if (data.totals.dimension === undefined) detailPage.value = data.allocations_page
 show(data)
}
/** Hláška o souběžné změně patří ke zdroji, který uživatel ještě má otevřený. */
async function reloadStale() {
 const target = selected.value
 const loaded = await loadDetail(true)
 if (!alive || selected.value !== target) return
 error.value = ''; conflict.value = t(loaded ? 'nonprofitFunding.work.stale' : 'nonprofitFunding.work.staleNotLoaded')
 if (missed) void reload()
}
/** Každý zápis jde tudy. */
function save(work: () => Promise<FundingWorkDetail>, text: string): Promise<boolean> { conflict.value = ''; return run(work, data => applied(data, text), true) }
/**
 * Konflikt verze: dialog se zavře (drží starou verzi i rozepsané hodnoty nad starým stavem) a načte se
 * aktuální detail. Uživatel akci otevře znovu nad novými daty, nic tiše nepřepíše.
 */
async function guarded(work: () => Promise<FundingWorkDetail>, text: string) {
 const ok = await save(work, text)
 if (!ok && error.value === t('nonprofitFunding.work.stale')) { dialog.value = null; await reloadStale() }
}

// ------------------------------------------------------------------ dialogy
type Dialog = { kind: 'manual'; group: FundingWorkGroup | null; line: FundingWorkCandidate | null } | { kind: 'remove-manual'; group: FundingWorkGroup } | { kind: 'source' } | { kind: 'costs' } | { kind: 'incomes' } | { kind: 'cancel'; source: FundingWorkDetail['source'] }
 | { kind: 'amount'; allocation: FundingWorkAllocation } | { kind: 'remove'; link: FundingWorkAllocation | FundingWorkIncome; income: boolean }
 | { kind: 'relink'; link: FundingWorkAllocation | FundingWorkIncome; income: boolean }
const dialog = ref<Dialog | null>(null)
const reason = ref(''), amount = ref(''), note = ref(''), relinkLine = ref(0)

// Formulář zdroje
const form = ref<FundingWorkSourceInput | null>(null), budget = ref(''), providerSearch = ref(''), choices = ref<FundingWorkChoices | null>(null)
const activityOptions = computed(() => (choices.value?.activities || []).map(a => ({ value: String(a.id), label: a.label })))
const accountOptions = computed(() => (choices.value?.accounts || []).map(a => ({ value: a.code, label: a.label })))
const conditions = ref<ConditionsForm>(conditionsForm()), items = ref<ItemForm[]>([])
const formValid = computed(() => {
 const f = form.value
 return !!f && !!conditionsInput(conditions.value) && !!itemsInput(items.value) && !!f.provider_id && !!f.title.trim() && !!fundingCents(budget.value) && !!f.valid_from && !!f.valid_to && f.valid_from <= f.valid_to
})
/** Zdroj ve stavu, ze kterého formulář vznikl. Detail se pod otevřeným oknem může načíst znovu a novější verze by zakryla cizí změnu. */
const edited = ref<FundingWorkDetail['source'] | null>(null)
const editingSource = computed(() => edited.value !== null)
/** Identifikátor nového zdroje: opakované odeslání téhož formuláře druhý zdroj nezaloží. */
let newSourceKey = ''
/** Nový zdroj se mohl uložit (nebo se teprve ukládá) a přehled období ho ještě neukázal: další formulář nese týž identifikátor, aby nezaložil druhý. */
let maybeCreated: { period: number; known: Set<number> } | null = null
function createdShown(data: FundingWorkOverview) {
 if (maybeCreated?.period === data.period.id && data.sources.some(s => !maybeCreated!.known.has(s.id))) maybeCreated = null
}
async function createSource(body: FundingWorkSourceInput): Promise<boolean> {
 const ok = await save(() => api.create(props.supplier, period.value, { ...body, idempotency_key: newSourceKey }), t('nonprofitFunding.work.saved'))
 if (ok) maybeCreated = null
 else if (unclear) { maybeCreated ??= { period: period.value, known: new Set((overview.value?.sources || []).map(s => s.id)) }; error.value = t('nonprofitFunding.work.createUnclear') }
 return ok
}
/** Popisek vybraného poskytovatele; hledání ho může z nabídky vyřadit. */
const providerLabel = ref('')
watch(() => form.value?.provider_id, id => { providerLabel.value = choices.value?.providers.find(p => p.id === id)?.label ?? (edited.value?.provider_id === id ? edited.value?.provider_label ?? '' : '') })
async function loadChoices() { await run(() => api.choices(props.supplier, period.value, providerSearch.value), data => { choices.value = data }) }
async function newSource() {
 const p = periods.value.find(x => x.id === period.value)
 if (maybeCreated?.period !== period.value) { maybeCreated = null; newSourceKey = requestKey() }
 edited.value = null; budget.value = ''; providerSearch.value = ''; reason.value = ''
 conditions.value = conditionsForm(); items.value = []
 form.value = { provider_id: 0, kind: 'operating_grant', title: '', contract_ref: null, budget_cents: 0, valid_from: p?.starts_on || appIsoDate(), valid_to: p?.ends_on || appIsoDate(), activity_kind_ids: [], account_prefixes: [], legacy_source_key: null }
 dialog.value = { kind: 'source' }
 await loadChoices()
}
async function editSource() {
 if (!detail.value) return
 const s = detail.value.source
 edited.value = s; budget.value = amountText(s.budget_cents); providerSearch.value = s.provider_label; reason.value = ''
 conditions.value = conditionsForm(s); items.value = itemsForm(s.budget_items)
 form.value = { provider_id: s.provider_id, kind: s.kind, title: s.title, contract_ref: s.contract_ref, budget_cents: s.budget_cents, valid_from: s.valid_from, valid_to: s.valid_to, activity_kind_ids: [...s.activity_kind_ids], account_prefixes: [...s.account_prefixes], legacy_source_key: s.legacy_source_key }
 dialog.value = { kind: 'source' }
 await loadChoices()
}
/** Zdroj, který podmínky z dimenzí nebo položky rozpočtu má nebo dostane, se ukládá přes náhled. */
const needsPreview = computed(() => conditions.value.action.length > 0 || items.value.length > 0 || !!edited.value?.conditions?.action.length || !!edited.value?.budget_items?.length)
function sourceBody(): FundingWorkSourceInput | null {
 const f = form.value, cents = fundingCents(budget.value), settings = conditionsInput(conditions.value), budgetItems = itemsInput(items.value)
 if (!f || !cents || !settings || !budgetItems || !formValid.value) return null
 return { ...f, budget_cents: cents, contract_ref: f.contract_ref?.trim() || null, ...(needsPreview.value ? { ...settings, budget_items: budgetItems } : {}), ...(conditions.value.action.length ? { activity_kind_ids: [] } : {}) }
}
async function saveSource() {
 const body = sourceBody()
 if (!body) return
 if (needsPreview.value) { await startPreview(); return }
 const d = edited.value
 if (d) {
  await guarded(() => api.update(props.supplier, period.value, d.id, { ...body, expected_version: d.row_version, reason: reason.value }), t('nonprofitFunding.work.saved'))
 } else {
  await createSource(body)
 }
}

// Náhled změny: server spočítá dopad, uloží se až potvrzení stejného výsledku.
const preview = ref<FundingWorkPreview | null>(null), previewing = ref(false), refreshing = ref(false), previewNotice = ref(''), decisions = ref<Record<string, FundingDecision>>({}), previewedWith = ref('')
let previewRun = 0
/** Server poslední náhled nebo rozhodnutí odmítl; nejbližší úspěšný výpočet na to upozorní, i když řádky vyjdou stejně. */
let refused = false
const decisionKey = (d: Record<string, FundingDecision>) => JSON.stringify(Object.entries(d).sort(([a], [b]) => a.localeCompare(b)))
const wanted = (p: FundingWorkPreview) => [...p.links.filter(l => l.review_reason).map(l => `l${l.allocation_id}`), ...p.exceptions.map(x => `x${x.exception_id}`)]
const undecided = computed(() => preview.value ? wanted(preview.value).filter(k => !decisions.value[k]).length : 0)
/** Vazba, u které zvolené rozhodnutí nejde provést. */
const blockedLink = ref<{ document_key: string; account_id: number; text: string } | null>(null)
const previewReady = computed(() => !!preview.value && !previewing.value && !undecided.value && previewedWith.value === decisionKey(decisions.value))
function decisionBody(chosen = decisions.value): FundingDecisions {
 const of = (kind: string) => Object.entries(chosen).filter(([k]) => k.startsWith(kind)).map(([k, decision]) => ({ id: Number(k.slice(1)), decision }))
 return { review_links: of('l').map(({ id, decision }) => ({ allocation_id: id, decision })), review_exceptions: of('x').map(({ id, decision }) => ({ exception_id: id, decision })) }
}
function resetPreview() { ++previewRun; refused = false; previewing.value = false; preview.value = null; previewNotice.value = ''; decisions.value = {}; previewedWith.value = ''; refreshing.value = false; blockedLink.value = null }
/**
 * Řádky náhledu v podobě, o které uživatel rozhoduje; na rozhodnutích samotných nezávisí.
 * Při vypnutí podmínek částky „po“ na rozhodnutí závisí, proto se tam neporovnávají.
 */
function previewRows(p: FundingWorkPreview) {
 return new Map<string, string>([...p.links.map(l => [`l${l.allocation_id}`, JSON.stringify([l.document_key, l.document_no, l.date, l.account_id, l.review_reason, l.amount_cents, l.dimension_cents])] as const),
  ...p.exceptions.map(x => [`x${x.exception_id}`, JSON.stringify([x.before_cents, x.amount_cents, x.action_before_cents, x.action_cents, x.keep_blocked, x.reason, ...(p.after.dimension ? [x.after_cents, x.action_after_cents] : [])])] as const)])
}
/** Potvrdit jde jen výsledek posledního výpočtu. Opuštěný výpočet („left“) se okna už netýká: `failure` mezitím mohla nastavit jiná akce. */
async function computePreview(chosen = decisions.value): Promise<'ok' | 'failed' | 'left'> {
 const body = sourceBody(), d = edited.value
 if (!body) return 'left'
 const ticket = ++previewRun, key = decisionKey(chosen)
 previewing.value = true; previewedWith.value = ''; error.value = ''; failure = {}; blockedLink.value = null
 try {
  const data = await api.preview(props.supplier, period.value, { ...body, source_id: d?.id ?? null, ...(d ? { expected_version: d.row_version } : { idempotency_key: newSourceKey }), ...decisionBody(chosen) })
  if (!alive || ticket !== previewRun) return 'left'
  const before = preview.value && previewRows(preview.value), now = previewRows(data)
  preview.value = data; previewedWith.value = key
  // Rozhodnutí platí jen pro řádek, jaký uživatel viděl. Podklady se mohly změnit, i když server nic neodmítl.
  if (refused || (before && (now.size !== before.size || [...now].some(([k, row]) => before.get(k) !== row)))) previewNotice.value = t('nonprofitFunding.dim.previewChanged')
  refused = false
  if (before) decisions.value = Object.fromEntries(Object.entries(decisions.value).filter(([k]) => now.has(k) && now.get(k) === before.get(k)))
  return 'ok'
 } catch (e) {
  if (!alive || ticket !== previewRun) return 'left'
  error.value = message(e)
  if (failure.code === 'funding_work_idempotency_conflict') missed = true
  if (failure.document_key) blockedLink.value = { document_key: failure.document_key, account_id: failure.account_id ?? 0, text: error.value }
  return 'failed'
 } finally { if (alive && ticket === previewRun) previewing.value = false }
}
async function startPreview() {
 resetPreview()
 if (await computePreview() === 'failed' && failure.code === 'funding_work_version_conflict') await staleSource()
}
/** Zdroj mezitím uložil někdo jiný: formulář drží starou verzi, proto se zavře a načte se aktuální detail. */
async function staleSource() { resetDialog(); dialog.value = null; await reloadStale() }
async function decide(next: Record<string, FundingDecision>) {
 decisions.value = next; previewNotice.value = ''
 if (undecided.value || await computePreview() !== 'failed') return
 if (failure.code === 'funding_work_version_conflict') await staleSource()
 // Chyba u jednoho dokladu neznamená změnu podkladů: rozhodnutí u něj nejde provést a hláška říká proč.
 else if (!failure.document_key && ['funding_work_review_links', 'funding_work_review_exceptions'].includes(failure.code || '')) await refreshPreview()
}
/** Server rozhodnutí odmítl: náhled se spočítá bez nich a znovu s těmi, která zůstala platná. Nepovedený výpočet jde zopakovat. */
async function refreshPreview() {
 refreshing.value = refused = true
 let done = await computePreview({})
 if (done === 'ok' && !undecided.value && Object.keys(decisions.value).length) {
  done = await computePreview()
  // Ani tenhle výpočet neprošel, upozornění má dostat až ten, který jde potvrdit.
  refused = done === 'failed'
 }
 if (done === 'left') return
 refreshing.value = false
 if (done === 'failed' && failure.code === 'funding_work_version_conflict') await staleSource()
}
async function confirmSource() {
 const body = sourceBody(), d = edited.value
 if (!body || !previewReady.value) return
 const ok = d ? await save(() => api.update(props.supplier, period.value, d.id, { ...body, expected_version: d.row_version, reason: reason.value, preview_hash: preview.value!.preview_hash, ...decisionBody() }), t('nonprofitFunding.work.saved'))
  : await createSource(body)
 if (ok) return
 // Nový zdroj už může být uložený: opakované potvrzení téhož náhledu ho vrátí, nový náhled server odmítne.
 if (!d && unclear) return
 // Změna podkladů se může ohlásit i jiným kódem než konfliktem, proto se před dalším potvrzením vždy počítá znovu.
 previewedWith.value = ''
 if (d && ['funding_work_version_conflict', 'funding_work_review_links', 'funding_work_review_exceptions'].includes(failure.code || '')) await refreshPreview()
}

// Ruční částka dokladu u zdroje z dimenzí
type ManualFacts = Omit<FundingWorkManualState, 'available_cents'>
/** Částky okna; po konfliktu i hodnota, kterou uživatel viděl při otevření. */
const manualFacts = computed(() => {
 const now = manualNow.value, before = manualBefore.value
 const fields = [['net', 'net_cents'], ['byDimensions', 'dimension_cents'], ['claimedSoFar', 'claimed_cents'], ['actionSoFar', 'action_cents'], ['unresolvedSoFar', 'unresolved_cents']] as const
 const known = manualGuessed.value ? null : before
 return now ? fields.filter(([label, key]) => label === 'unresolvedSoFar' ? !!known && known[key] !== now[key] : label !== 'net' || !manualGuessed.value || !!before).map(([label, key]) => ({ label, cents: now[key], before: known && known[key] !== now[key] ? known[key] : null })) : []
})
/** Uložené náklady akce, které mezitím změnil někdo jiný; ve výsledné částce to vidět být nemusí. */
const manualOtherAction = computed(() => {
 const before = manualBefore.value, now = manualNow.value?.exception?.action_cents ?? null
 return !before || now === (before.exception?.action_cents ?? null) ? '' : now === null ? t('nonprofitFunding.dim.otherActionNone') : t('nonprofitFunding.dim.otherAction', { amount: money(now) })
})
/** Uložený důvod, který mezitím změnil někdo jiný; dalším uložením by se přepsal. */
const manualOtherReason = computed(() => { const before = manualBefore.value, now = manualNow.value?.exception?.reason || ''; return before && now !== (before.exception?.reason || '') ? now || '—' : '' })
const actionAmount = ref(''), manualOpen = ref(0), manualMax = ref<number | null>(null), manualNow = ref<ManualFacts | null>(null), manualBefore = ref<ManualFacts | null>(null), manualVersion = ref<number | null>(null)
/** Řádek z nabídky, ke kterému server podklady dokladu neposlal: částky okna jsou do odpovědi serveru jen odhad. */
const manualGuessed = ref(false)
/** Částka u řádku z nabídky se po změně dokladu vyprázdnila. */
const manualCleared = ref(false)
/** Jakmile ji uživatel znovu vyplní, hláška o vymazání už neplatí. */
const manualEmptied = computed(() => manualCleared.value && !amount.value.trim())
const manualCode = computed(() => dialog.value?.kind === 'manual' ? dialog.value.group?.account_code || dialog.value.line?.account_code || '' : '')
/** Podíl by se bez nákladů akce počítal z nejisté částky. */
const actionRequired = computed(() => {
 const s = detail.value?.source, prefixes = s?.action_account_prefixes || []
 return !!s && hasShare(s) && manualOpen.value > 0 && (!prefixes.length || prefixes.some(p => manualCode.value.toUpperCase().startsWith(p.toUpperCase())))
})
const actionTooLow = computed(() => { const cents = fundingCentsOrZero(amount.value), action = fundingCentsOrZero(actionAmount.value); return cents !== null && action !== null && action < cents })
const manualValid = computed(() => {
 const cents = fundingCentsOrZero(amount.value), blank = !actionAmount.value.trim(), action = blank ? null : fundingCentsOrZero(actionAmount.value)
 return cents !== null && (blank ? !actionRequired.value : action !== null && action >= cents) && (cents > 0 || !!note.value.trim())
})
function manualBase(now: FundingWorkManualState) { manualOpen.value = now.unresolved_cents; manualMax.value = now.available_cents; manualNow.value = now; manualBefore.value = null; manualVersion.value = now.exception?.row_version ?? null }
/** Předvyplní se jen částka, která jde uložit a dosavadní hrazené nesníží; jinak ji musí zadat uživatel. */
function manualOffer(now: FundingWorkManualState, cents: number) { return now.claimed_cents > now.available_cents ? '' : amountText(Math.min(now.available_cents, Math.max(0, cents))) }
function openManual(group: FundingWorkGroup) {
 manualGuessed.value = false
 const x = group.exception, now = { net_cents: group.net_cents, dimension_cents: group.dimension_cents, claimed_cents: group.claimed_cents, action_cents: group.action_cents, available_cents: Math.max(0, group.net_cents), unresolved_cents: group.unresolved_cents, exception: x }
 manualBase(now)
 amount.value = x ? amountText(x.amount_cents) : manualOffer(now, group.claimed_cents); actionAmount.value = x?.action_cents != null ? amountText(x.action_cents) : ''; note.value = x?.reason || ''
 dialog.value = { kind: 'manual', group, line: null }
}
/**
 * Ruční částka nahradí všechno, co zdroj z dokladu a účtu hradí, a nejde z ní poznat, které řádky obsahuje. Částku proto zadá uživatel,
 * volná část vybraného řádku se k hrazenému nepřičítá.
 */
function openManualLine(line: FundingWorkCandidate) {
 stopOffer(); manualGuessed.value = !line.manual
 const now = line.manual || { net_cents: line.amount_cents, dimension_cents: 0, claimed_cents: 0, action_cents: 0, available_cents: line.amount_cents, unresolved_cents: 0, exception: null }, x = now.exception
 manualBase(now)
 amount.value = ''; manualCleared.value = false; actionAmount.value = x?.action_cents != null ? amountText(x.action_cents) : ''; note.value = x?.reason || ''
 dialog.value = { kind: 'manual', group: null, line }
}
/** S čím se nové údaje porovnají. Odhad u řádku bez podkladů nahradí první skutečné částky ze serveru. */
function manualPrevious(): ManualFacts | null {
 if (!manualBefore.value || !manualGuessed.value) return manualBefore.value || manualNow.value
 manualGuessed.value = false
 return { ...manualNow.value!, exception: manualBefore.value.exception }
}
async function saveManual() {
 const d = dialog.value, source = detail.value?.source.id
 if (d?.kind !== 'manual' || !source || !manualValid.value) return
 const target = d.group ? { document_key: d.group.document_key, account_id: d.group.account_id } : { line_id: d.line!.id }
 const ok = await save(() => api.saveManual(props.supplier, period.value, source, { ...target, amount_cents: fundingCentsOrZero(amount.value)!, action_cents: actionAmount.value.trim() ? fundingCentsOrZero(actionAmount.value) : null,
  unresolved_cents: manualOpen.value, seen_net_cents: manualNow.value!.net_cents, seen_claimed_cents: manualNow.value!.claimed_cents, seen_action_cents: manualNow.value!.action_cents, reason: note.value.trim() || null, expected_version: manualVersion.value }), t('nonprofitFunding.work.saved'))
 if (ok) return
 if (failure.capacity_cents !== undefined) manualMax.value = failure.capacity_cents
 if (failure.unresolved_cents !== undefined) manualOpen.value = failure.unresolved_cents
 if (failure.code !== 'funding_work_version_conflict') return
 // Doklad se mezitím změnil: okno dostane nové údaje z odpovědi, zadané hodnoty zůstanou, jen u řádku z nabídky se částka vyprázdní.
 error.value = ''; conflict.value = t('nonprofitFunding.dim.documentChanged')
 if (failure.current) { const before = manualPrevious(); manualBase(failure.current); manualBefore.value = before }
 if (d.line) { amount.value = ''; manualCleared.value = true }
 if (await loadCosts() && dialog.value === d && d.group) {
  const group = detail.value?.groups?.find(g => g.key === d.group!.key)
  if (group) dialog.value = { kind: 'manual', group, line: null }
 }
}
async function saveRemoveManual() {
 const d = dialog.value
 if (d?.kind !== 'remove-manual' || !d.group.exception || !reason.value.trim()) return
 await guarded(() => api.removeManual(props.supplier, period.value, d.group.exception!.id, d.group.exception!.row_version, reason.value), t('nonprofitFunding.dim.manualRemoved'))
}

// Výběr řádků deníku (náklady nebo výnosy)
const candidates = ref<FundingWorkCandidate[]>([]), candidateMore = ref(false), candidatePage = ref(1), candidateSearch = ref('')
const picked = ref<Record<number, string>>({})
const pickedCount = computed(() => Object.keys(picked.value).length)
/** Vedle zdrojů z dimenzí server hledá po částech; `next` je místo, odkud pokračovat. */
const offer = ref<{ state: 'searching' | 'paused' | 'stopped' | 'failed' | 'done'; next: string | null; to: string | null } | null>(null)
let appliedSearch = ''
let offerRun = 0
const OFFER_PAGE = 50
function stopOffer() { ++offerRun; if (offer.value?.state === 'searching') offer.value = { ...offer.value, state: 'stopped' } }
async function loadCandidates() {
 if (!detail.value || !dialog.value) return
 stopOffer(); offer.value = null
 const source = detail.value.source.id, kind = dialog.value.kind, page = candidatePage.value, search = candidateSearch.value
 await run(() => kind === 'costs' ? api.costCandidates(props.supplier, period.value, source, search, page) : api.incomeCandidates(props.supplier, period.value, source, search, page),
  data => {
   appliedSearch = search
   candidates.value = data.rows; candidateMore.value = data.more
   if (kind === 'costs' && data.next) { offer.value = { state: 'paused', next: data.next, to: data.searched_to ?? null }; if (data.rows.length < OFFER_PAGE && candidateSearch.value === search) void continueOffer(data.rows.length) }
  })
}
/** Hledá dál, dokud nepřibude stránka řádků, neskončí období, nebo ho uživatel nezastaví. */
async function continueOffer(found = 0) {
 if (!detail.value || !offer.value?.next) return
 if (candidateSearch.value !== appliedSearch) return searchCandidates()
 const ticket = ++offerRun, source = detail.value.source.id, search = appliedSearch
 while (offer.value?.next) {
  offer.value = { ...offer.value, state: 'searching' }
  try {
   const data = await api.costCandidates(props.supplier, period.value, source, search, 1, offer.value.next!)
   if (!alive || ticket !== offerRun) return
   const known = new Set(candidates.value.map(r => r.id)), fresh = data.rows.filter(r => !known.has(r.id))
   candidates.value = [...candidates.value, ...fresh]
   found += fresh.length
   offer.value = { state: data.next ? 'searching' : 'done', next: data.next ?? null, to: data.searched_to ?? null }
  } catch {
   if (alive && ticket === offerRun) offer.value = { ...offer.value, state: 'failed' }
   return
  }
  if (found >= OFFER_PAGE && offer.value.next) { offer.value = { ...offer.value, state: 'paused' }; return }
 }
}
function searchCandidates() { candidatePage.value = 1; void loadCandidates() }
function openCandidates(kind: 'costs' | 'incomes') { picked.value = {}; candidatePage.value = 1; candidateSearch.value = ''; candidates.value = []; dialog.value = { kind }; void loadCandidates() }
function togglePick(row: FundingWorkCandidate) {
 const next = { ...picked.value }
 if (row.id in next) delete next[row.id]
 else {
  // Předvyplní volnou část řádku, nejvýše zbývající rozpočet zdroje.
  const free = row.capacity_cents ?? row.amount_cents
  const remaining = (detail.value?.totals.remaining_cents ?? 0) - Object.values(next).reduce((sum, v) => sum + (fundingCents(v) ?? 0), 0)
  next[row.id] = amountText(remaining > 0 ? Math.min(free, remaining) : free)
 }
 picked.value = next
}
function page(delta: number) {
 if (candidateSearch.value !== appliedSearch) return searchCandidates()
 candidatePage.value = Math.max(1, candidatePage.value + delta)
 void loadCandidates()
}
const pickedValid = computed(() => pickedCount.value > 0 && (dialog.value?.kind !== 'costs' || Object.values(picked.value).every(v => fundingCents(v) !== null)))
async function savePicked() {
 if (!detail.value || !pickedValid.value) return
 const source = detail.value.source.id
 stopOffer()
 if (dialog.value?.kind === 'costs') {
  const items = Object.entries(picked.value).map(([line, value]) => ({ line_id: Number(line), amount_cents: fundingCents(value)! }))
  await save(() => api.allocate(props.supplier, period.value, source, items), t('nonprofitFunding.work.allocatedDone'))
 } else {
  await save(() => api.addIncomes(props.supplier, period.value, source, Object.keys(picked.value).map(Number)), t('nonprofitFunding.work.saved'))
 }
}

function openAmount(allocation: FundingWorkAllocation) { amount.value = amountText(allocation.amount_cents); note.value = allocation.note || ''; dialog.value = { kind: 'amount', allocation } }
async function saveAmount() {
 const d = dialog.value, cents = fundingCents(amount.value)
 if (d?.kind !== 'amount' || !cents) return
 await guarded(() => api.updateAllocation(props.supplier, period.value, d.allocation.id, cents, note.value.trim() || null, d.allocation.row_version), t('nonprofitFunding.work.saved'))
}
function openRemove(link: FundingWorkAllocation | FundingWorkIncome, income: boolean) { reason.value = ''; dialog.value = { kind: 'remove', link, income } }
async function saveRemove() {
 const d = dialog.value
 if (d?.kind !== 'remove' || !reason.value.trim()) return
 await guarded(() => d.income ? api.removeIncome(props.supplier, period.value, d.link.id, d.link.row_version, reason.value) : api.removeAllocation(props.supplier, period.value, d.link.id, d.link.row_version, reason.value), t('nonprofitFunding.work.removed'))
}
function openRelink(link: FundingWorkAllocation | FundingWorkIncome, income: boolean) {
 const first = link.relink_candidates?.[0]
 relinkLine.value = first?.id || 0
 amount.value = amountText(first && !income ? Math.min(link.amount_cents, first.amount_cents) : link.amount_cents)
 dialog.value = { kind: 'relink', link, income }
}
watch(relinkLine, line => {
 const d = dialog.value
 if (d?.kind !== 'relink' || d.income) return
 const target = d.link.relink_candidates?.find(c => c.id === line)
 if (target) amount.value = amountText(Math.min(d.link.amount_cents, target.amount_cents))
})
async function saveRelink() {
 const d = dialog.value, cents = fundingCents(amount.value)
 if (d?.kind !== 'relink' || !relinkLine.value || (!d.income && !cents)) return
 await guarded(() => d.income ? api.relinkIncome(props.supplier, period.value, d.link.id, relinkLine.value, d.link.row_version)
  : api.relinkAllocation(props.supplier, period.value, d.link.id, relinkLine.value, cents, d.link.row_version), t('nonprofitFunding.work.relinked'))
}
async function saveCancel() {
 const d = dialog.value
 if (d?.kind !== 'cancel' || !reason.value.trim()) return
 await guarded(() => api.cancel(props.supplier, period.value, d.source.id, d.source.row_version, reason.value), t('nonprofitFunding.work.cancelled'))
}
/** Soupiska dokladů zdroje (XLSX, #356); stačí právo čtení. */
async function downloadDocuments() {
 const d = detail.value
 if (d) await run(() => api.documentList(props.supplier, d.source.period_id, d.source.id))
}
/** Balíček podkladů zdroje (ZIP, #356); zdroj se drží zvlášť, aby ho změna detailu pod oknem nepřehodila. */
const packageSource = ref<FundingWorkDetail['source'] | null>(null)
function resetDialog() { stopOffer(); offer.value = null; resetPreview() }
function close() { if (!busy.value) { resetDialog(); dialog.value = null; error.value = ''; conflict.value = ''; if (missed) void reload() } }
// Rozepsaný formulář se bez dotazu nezahodí, ať se okno zavírá křížkem, Escapem nebo tlačítkem. Výběr řádků v nabídce formulář není.
const { dirty, reset: dirtyFromNow } = useFormBaseline(() => [form.value, budget.value, conditions.value, items.value, reason.value, amount.value, actionAmount.value, note.value, relinkLine.value, decisions.value], () => dialog.value !== null)
watch(() => dialog.value?.kind, kind => { if (kind) conflict.value = notice.value = ''; if (kind) void nextTick(dirtyFromNow) })
async function cancelDialog() { if (!dirty.value || await confirmDiscardChanges()) close() }
/** Tlačítko je dole a hláška nahoře; v dlouhém okně by chyba zůstala mimo výhled. */
watch(alertText, text => { if (text && dialog.value) void nextTick(() => document.querySelector('[data-section="dialog-error"]')?.scrollIntoView?.({ block: 'nearest' })) })

// ------------------------------------------------------------------ akce
const listActions = computed<ActionItem[]>(() => [
 { key: 'new', label: t('nonprofitFunding.work.newSource'), icon: 'plus', tier: 'primary', variant: 'primary', show: props.canManage, disabled: busy.value || !editable.value, disabledReason: overview.value && !overview.value.editable ? t('nonprofitFunding.work.periodClosed') : undefined, run: () => { void newSource() } },
 { key: 'reload', label: t('nonprofitFunding.reload'), icon: 'cycle', disabled: busy.value, run: () => { void reload() } },
])
const detailActions = computed<ActionItem[]>(() => [
 { key: 'add-costs', label: t('nonprofitFunding.work.addCosts'), icon: 'plus', tier: 'primary', variant: 'primary', show: props.canManage, disabled: busy.value || !detailEditable.value, run: () => openCandidates('costs') },
 { key: 'add-income', label: t('nonprofitFunding.work.addIncome'), icon: 'coin', variant: 'neutral', show: props.canManage, disabled: busy.value || !detailEditable.value, run: () => openCandidates('incomes') },
 { key: 'document-list', label: t('accounting.journal.document_list'), icon: 'clipboardCheck', variant: 'neutral', disabled: busy.value, run: () => { void downloadDocuments() } },
 { key: 'document-package', label: t('nonprofitFunding.package'), icon: 'archive', variant: 'neutral', disabled: busy.value || detail.value?.source.status === 'cancelled', disabledReason: detail.value?.source.status === 'cancelled' ? t('nonprofitFunding.packageCancelled') : undefined, run: () => { packageSource.value = detail.value?.source ?? null } },
 { key: 'edit', label: t('nonprofitFunding.work.editSource'), icon: 'edit', variant: 'neutral', show: props.canManage, disabled: busy.value || !detailEditable.value, run: () => { void editSource() } },
 { key: 'cancel-source', label: t('nonprofitFunding.work.cancelSource'), icon: 'trash', tier: 'overflow', variant: 'danger', show: props.canManage, disabled: busy.value || !detailEditable.value || (!fromDimensions.value && !!detail.value?.totals.allocation_count), disabledReason: !fromDimensions.value && detail.value?.totals.allocation_count ? t('nonprofitFunding.work.cancelBlocked') : undefined, run: () => { reason.value = ''; dialog.value = { kind: 'cancel', source: detail.value!.source } } },
])
interface RowAction { key: string; label: string; icon: keyof typeof ICONS; cls: string; run: () => void }
/** Akce řádku výnosu/nákladu – stejné v tabulce i v kartě na telefonu. */
function rowActions(link: FundingWorkAllocation | FundingWorkIncome, income: boolean): RowAction[] {
 if (!detailEditable.value) return []
 const out: RowAction[] = []
 if (link.relink_candidates?.length) out.push({ key: income ? 'relink-income' : 'relink', label: t('nonprofitFunding.work.relink'), icon: 'link', cls: btnOutlineSm('primary'), run: () => openRelink(link, income) })
 if (!income && link.state === 'ok') out.push({ key: 'amount', label: t('nonprofitFunding.work.editAmount'), icon: 'edit', cls: btnOutlineSm('neutral'), run: () => openAmount(link as FundingWorkAllocation) })
 out.push({ key: income ? 'remove-income' : 'remove', label: t('nonprofitFunding.work.remove'), icon: 'trash', cls: btnOutlineSm('danger'), run: () => openRemove(link, income) })
 return out
}
const dialogActions = computed<DialogAction[]>(() => {
 const d = dialog.value
 const closeAction: DialogAction = { key: 'close', label: t('common.cancel'), icon: 'x', disabled: busy.value, run: () => { void cancelDialog() } }
 if (!d) return []
 const primary = (label: string, enabled: boolean, go: () => void, variant: DialogAction['variant'] = 'primary', icon: DialogAction['icon'] = 'check'): DialogAction => ({ key: 'save', label, icon, tier: 'primary', variant, disabled: busy.value || !enabled, run: go })
 switch (d.kind) {
  case 'source': if (preview.value || previewing.value) return [{ key: 'back-to-form', label: t('nonprofitFunding.dim.backToForm'), icon: 'chevronLeft', disabled: busy.value, run: () => { resetPreview(); error.value = '' } },
   primary(t('nonprofitFunding.dim.confirm'), previewReady.value, () => { void confirmSource() })]
   return [closeAction, primary(t(needsPreview.value ? 'nonprofitFunding.dim.showPreview' : 'nonprofitFunding.work.save'), formValid.value, () => { void saveSource() })]
  case 'manual': return [closeAction, primary(t('nonprofitFunding.work.save'), manualValid.value, () => { void saveManual() })]
  case 'remove-manual': return [closeAction, primary(t('nonprofitFunding.dim.removeManual'), !!reason.value.trim(), () => { void saveRemoveManual() }, 'danger', 'trash')]
  case 'costs': case 'incomes': return d.kind === 'costs' && fromDimensions.value ? [closeAction] : [closeAction, primary(t('nonprofitFunding.work.assign', { count: pickedCount.value }), pickedValid.value, () => { void savePicked() })]
  case 'amount': return [closeAction, primary(t('nonprofitFunding.work.save'), fundingCents(amount.value) !== null, () => { void saveAmount() })]
  case 'remove': return [closeAction, primary(t('nonprofitFunding.work.remove'), !!reason.value.trim(), () => { void saveRemove() }, 'danger', 'trash')]
  case 'relink': return [closeAction, primary(t('nonprofitFunding.work.relink'), !!relinkLine.value && (d.income || fundingCents(amount.value) !== null), () => { void saveRelink() }, 'primary', 'link')]
  case 'cancel': return [closeAction, primary(t('nonprofitFunding.work.cancelSource'), !!reason.value.trim(), () => { void saveCancel() }, 'danger', 'trash')]
 }
 return [closeAction]
})
const dialogTitle = computed(() => {
 const d = dialog.value
 if (!d) return ''
 return {
  source: t(editingSource.value ? 'nonprofitFunding.work.editSource' : 'nonprofitFunding.work.newSource'), costs: t('nonprofitFunding.work.addCosts'),
  incomes: t('nonprofitFunding.work.addIncome'), amount: t('nonprofitFunding.work.editAmount'), remove: t('nonprofitFunding.work.remove'),
  manual: t('nonprofitFunding.dim.manualTitle'), 'remove-manual': t('nonprofitFunding.dim.removeManual'), relink: t('nonprofitFunding.work.relink'), cancel: t('nonprofitFunding.work.cancelSource'),
 }[d.kind]
})
const kinds: FundingKind[] = ['operating_grant', 'investment_grant', 'gift']

watch(period, () => { conflict.value = ''; stopTotals(); ++costsRun; selected.value = 0; detail.value = null; overview.value = null; void loadOverview() })
watch(() => props.supplier, () => { packageSource.value = null; generation++; held = false; conflict.value = ''; stopTotals(); ++costsRun; resetDialog(); dialog.value = null; selected.value = 0; detail.value = null; void reload() })
onMounted(() => { void reload().then(() => { mounted = true }) })
// Po návratu na stránku (KeepAlive) načíst znovu: řádky deníku mohl mezitím přeúčtovat nebo stornovat jiný doklad.
onActivated(() => { if (mounted) void reload() })
onBeforeUnmount(() => { alive = false; generation++; ++totalsRun; ++costsRun; ++offerRun; ++previewRun })
// Návrat ze záložky Potvrzené zdroje (J6): upozornění na souběh s J6 se mohla změnit.
defineExpose({ reload })
</script>

<template>
 <div ref="root" class="space-y-5" data-section="funding-work">
  <p class="text-sm text-neutral-500">{{ t('nonprofitFunding.work.help') }}</p>
  <p v-if="!canManage" role="status" class="text-sm text-neutral-500" data-section="work-readonly">{{ t('nonprofitFunding.work.readOnly') }}</p>
  <p v-if="alertText && !dialog" role="alert" :class="errorBox" data-section="work-error">{{ alertText }}</p>
  <p v-if="notice" role="status" class="text-sm text-success-700" data-section="work-notice">{{ notice }}</p>

  <template v-if="!selected">
   <div class="flex flex-wrap items-end gap-3">
    <label :class="[formLabel, 'w-full max-w-lg']">{{ t('nonprofitFunding.work.period') }}
     <select v-model.number="period" :class="input" :disabled="busy" data-field="work-period"><option v-for="p in periods" :key="p.id" :value="p.id">{{ range(p.starts_on, p.ends_on) }} · {{ t(`nonprofitFunding.period_${p.status}`) }}</option></select>
    </label>
   </div>
   <ActionBar :actions="listActions" />
   <p v-if="busy && !overview" role="status" class="text-sm text-neutral-500" data-section="work-loading">{{ t('common.loading') }}</p>
   <p v-else-if="overview && !overview.sources.length" class="rounded-lg border border-neutral-200 bg-surface p-5 text-sm text-neutral-500 shadow-sm" data-section="work-empty">{{ t('nonprofitFunding.work.empty') }}</p>
   <template v-else-if="overview">
    <p v-if="dimensioned.length && (counting || failedTotals.length)" role="status" class="flex flex-wrap items-center gap-2 text-sm text-neutral-500" data-section="work-progress">{{ t('nonprofitFunding.dim.progress', { done: counted, total: dimensioned.length }) }}<span v-if="failedTotals.length" class="text-warning-700">{{ t('nonprofitFunding.dim.progressFailed', { count: failedTotals.length }) }}</span><button v-if="failedTotals.length && !counting" type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" data-action="retry-totals" @click="loadTotals"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitFunding.dim.retry') }}</button></p>
    <div class="hidden overflow-x-auto md:block" :class="card">
     <table class="w-full text-sm" data-section="work-sources">
      <thead class="bg-neutral-50 text-left text-xs uppercase tracking-wide text-neutral-500"><tr>
       <th class="px-3 py-2">{{ t('nonprofitFunding.name') }}</th><th class="px-3 py-2">{{ t('nonprofitFunding.provider') }}</th>
       <th class="px-3 py-2 text-right">{{ t('nonprofitFunding.work.budget') }}</th><th class="px-3 py-2 text-right">{{ t('nonprofitFunding.work.received') }}</th>
       <th class="px-3 py-2 text-right">{{ t('nonprofitFunding.work.allocated') }}</th><th class="px-3 py-2 text-right">{{ t('nonprofitFunding.work.documented') }}</th>
       <th class="px-3 py-2 text-right">{{ t('nonprofitFunding.remaining') }}</th><th class="px-3 py-2">{{ t('nonprofitFunding.work.state') }}</th>
      </tr></thead>
      <tbody>
       <tr v-for="s in overview.sources" :key="s.id" class="cursor-pointer border-t border-neutral-100 hover:bg-neutral-50" :data-source="s.id" @click="open(s.id)">
        <td class="px-3 py-2"><button type="button" class="text-left font-medium text-primary-700 hover:underline" @click.stop="open(s.id)">{{ s.title }}</button><div class="text-xs text-neutral-500">{{ t(`nonprofitFunding.kind_${s.kind}`) }}<template v-if="s.contract_ref"> · {{ s.contract_ref }}</template><span v-if="s.totals.dimension !== undefined" class="ml-2" :class="quietBadge('neutral')" data-badge="dimensions">{{ t('nonprofitFunding.dim.badge') }}</span></div></td>
        <td class="px-3 py-2">{{ s.provider_label }}</td>
        <td class="whitespace-nowrap px-3 py-2 text-right">{{ money(s.totals.budget_cents) }}</td><td class="whitespace-nowrap px-3 py-2 text-right">{{ money(s.totals.received_cents) }}</td>
        <td class="whitespace-nowrap px-3 py-2 text-right"><span v-if="s.costs_pending" class="text-xs text-neutral-500">{{ pendingText(s) }}</span><template v-else>{{ money(s.totals.allocated_cents) }}</template></td><td class="whitespace-nowrap px-3 py-2 text-right"><span v-if="s.costs_pending" class="text-xs text-neutral-500">{{ pendingText(s) }}</span><template v-else>{{ money(s.totals.documented_cents) }}</template></td>
        <td class="whitespace-nowrap px-3 py-2 text-right"><span v-if="s.costs_pending" class="text-xs text-neutral-500">{{ pendingText(s) }}</span><template v-else>{{ money(s.totals.remaining_cents) }}</template></td>
        <td class="px-3 py-2"><span v-if="s.status === 'cancelled'" :class="quietBadge('neutral')">{{ t('nonprofitFunding.work.cancelledBadge') }}</span><span v-else-if="reviewCount(s.totals)" class="whitespace-nowrap" :class="loudBadge('warning')" data-badge="review">{{ t('nonprofitFunding.work.reviewCount', { count: reviewCount(s.totals) }) }}</span><span v-else-if="failedTotals.includes(s.id)" :class="loudBadge('warning')" data-badge="totals-failed">{{ t('nonprofitFunding.dim.totalsFailed') }}</span><span v-else-if="s.costs_pending" class="text-xs text-neutral-500">{{ pendingText(s) }}</span><span v-else :class="quietBadge('success')">{{ t('nonprofitFunding.work.stateOk') }}</span></td>
       </tr>
      </tbody>
     </table>
    </div>
    <div class="space-y-3 md:hidden" data-section="work-cards">
     <button v-for="s in overview.sources" :key="s.id" type="button" class="block w-full rounded-lg border border-neutral-200 bg-surface p-4 text-left shadow-sm" :data-source="s.id" @click="open(s.id)">
      <span class="flex flex-wrap items-center justify-between gap-2"><span class="font-medium">{{ s.title }}</span><span v-if="s.status === 'cancelled'" :class="quietBadge('neutral')">{{ t('nonprofitFunding.work.cancelledBadge') }}</span><span v-else-if="reviewCount(s.totals)" :class="loudBadge('warning')">{{ t('nonprofitFunding.work.reviewCount', { count: reviewCount(s.totals) }) }}</span><span v-else-if="failedTotals.includes(s.id)" :class="loudBadge('warning')" data-badge="totals-failed">{{ t('nonprofitFunding.dim.totalsFailed') }}</span><span v-else-if="s.costs_pending" class="text-xs text-neutral-500">{{ pendingText(s) }}</span><span v-else :class="quietBadge('success')">{{ t('nonprofitFunding.work.stateOk') }}</span></span>
      <span class="block text-sm text-neutral-500">{{ s.provider_label }}<template v-if="s.totals.dimension !== undefined"> · {{ t('nonprofitFunding.dim.badge') }}</template></span>
      <span class="mt-2 grid grid-cols-2 gap-2 text-sm"><span><span class="block text-neutral-500">{{ t('nonprofitFunding.work.budget') }}</span>{{ money(s.totals.budget_cents) }}</span><span><span class="block text-neutral-500">{{ t('nonprofitFunding.remaining') }}</span>{{ s.costs_pending ? pendingText(s) : money(s.totals.remaining_cents) }}</span></span>
     </button>
    </div>
   </template>
  </template>

  <template v-else>
   <p v-if="busy && !detail" role="status" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
   <section v-if="detail" class="space-y-5" data-section="work-detail">
    <!-- Hlavička jako detail člena: odkaz zpět, název se stavem, údaje zdroje, akce vpravo. -->
    <header class="flex flex-col gap-3 md:flex-row md:items-start md:justify-between">
     <div class="min-w-0">
      <button type="button" class="inline-flex items-center gap-1 text-sm text-neutral-600 hover:text-neutral-900 disabled:opacity-50" :disabled="busy" data-action="back" @click="back"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.chevronLeft" /></svg>{{ t('nonprofitFunding.work.back') }}</button>
      <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1">
       <h2 class="min-w-0 break-words text-2xl font-semibold">{{ detail.source.title }}</h2>
       <span v-if="detail.source.status === 'cancelled'" :class="quietBadge('neutral')">{{ t('nonprofitFunding.work.cancelledBadge') }}</span>
       <span v-else-if="reviewCount(detail.totals)" :class="loudBadge('warning')">{{ t('nonprofitFunding.work.reviewCount', { count: reviewCount(detail.totals) }) }}</span>
       <span v-else-if="costs === 'failed'" :class="loudBadge('warning')" data-badge="costs-failed">{{ t('nonprofitFunding.dim.costsFailedBadge') }}</span><span v-else-if="detail.costs_pending" class="text-sm text-neutral-500">{{ costsText }}</span>
       <span v-else :class="quietBadge('success')">{{ t('nonprofitFunding.work.stateOk') }}</span>
      </div>
      <p class="mt-0.5 text-sm text-neutral-500" data-field="source-meta">{{ t(`nonprofitFunding.kind_${detail.source.kind}`) }} · {{ detail.source.provider_label }}<template v-if="detail.source.contract_ref"> · {{ detail.source.contract_ref }}</template> · {{ range(detail.source.valid_from, detail.source.valid_to) }}<template v-if="detail.source.account_prefixes.length"> · {{ t('nonprofitFunding.work.accountsShort') }} {{ detail.source.account_prefixes.join(', ') }}</template></p>
      <FundingConditionsLabel v-if="detail.source.conditions?.action.length" :conditions="detail.source.conditions" />
      <p v-if="detail.source.legacy_source_key" class="mt-0.5 text-sm text-neutral-500">{{ t('nonprofitFunding.work.legacyNote') }}</p>
     </div>
     <ActionBar :actions="detailActions" />
    </header>

    <section :class="[card, 'p-5']" data-section="work-summary">
     <h3 class="mb-3 text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('nonprofitFunding.work.summary') }}</h3>
     <dl class="grid gap-4 text-sm sm:grid-cols-3 lg:grid-cols-6" data-section="work-totals">
      <div><dt class="text-neutral-500">{{ t('nonprofitFunding.work.budget') }}</dt><dd class="mt-1 font-mono text-base tabular-nums">{{ money(detail.totals.budget_cents) }}</dd></div>
      <div><dt class="text-neutral-500">{{ t('nonprofitFunding.work.received') }}</dt><dd class="mt-1 font-mono text-base tabular-nums">{{ money(detail.totals.received_cents) }}</dd></div>
      <template v-if="fromDimensions">
       <div v-for="[key, cents] in ([['action', detail.totals.dimension?.action_cents], ['funded', detail.totals.allocated_cents], ['remaining', detail.totals.remaining_cents]] as const)" :key="key"><dt class="text-neutral-500">{{ t(key === 'remaining' ? 'nonprofitFunding.remaining' : `nonprofitFunding.dim.${key}`) }}</dt><dd class="mt-1" :class="detail.costs_pending ? 'text-sm text-neutral-500' : ['font-mono text-base tabular-nums', key === 'remaining' ? 'font-semibold' : '']" :data-total="key">{{ detail.costs_pending ? costsText : money(cents) }}</dd></div>
       <div><dt class="text-neutral-500">{{ t('nonprofitFunding.work.review') }}</dt><dd class="mt-1" :class="detail.costs_pending ? 'text-sm text-neutral-500' : ['text-base tabular-nums', reviewCount(detail.totals) ? 'text-warning-700' : '']" data-total="review">{{ detail.costs_pending ? costsText : reviewCount(detail.totals) }}</dd></div>
      </template>
      <template v-else>
       <div><dt class="text-neutral-500">{{ t('nonprofitFunding.work.allocated') }}</dt><dd class="mt-1 font-mono text-base tabular-nums">{{ money(detail.totals.allocated_cents) }}</dd></div>
       <div><dt class="text-neutral-500">{{ t('nonprofitFunding.work.documented') }}</dt><dd class="mt-1 font-mono text-base tabular-nums">{{ money(detail.totals.documented_cents) }}</dd></div>
       <div><dt class="text-neutral-500">{{ t('nonprofitFunding.remaining') }}</dt><dd class="mt-1 font-mono text-base font-semibold tabular-nums" data-total="remaining">{{ money(detail.totals.remaining_cents) }}</dd></div>
       <div><dt class="text-neutral-500">{{ t('nonprofitFunding.work.review') }}</dt><dd class="mt-1 text-base tabular-nums" :class="detail.totals.review_count ? 'text-warning-700' : ''" data-total="review">{{ detail.totals.review_count }} · <span class="font-mono">{{ money(detail.totals.review_cents) }}</span></dd></div>
      </template>
     </dl>
     <FundingEligible v-if="detail.totals.dimension || detail.totals.eligible" :editable="canManage && detailEditable" :source="detail.source" :totals="detail.totals" :busy="busy || costs === 'loading'" @reason="showReason" />
     <p v-if="detail.assessed_pending" role="status" class="mt-4 flex flex-wrap items-center gap-2 border-t border-neutral-100 pt-3 text-sm text-neutral-500" data-section="assessed-pending"><span>{{ t('nonprofitFunding.work.assessed') }}</span><span>{{ t(assessedFailed ? 'nonprofitFunding.work.assessedFailed' : 'nonprofitFunding.dim.counting') }}</span><button v-if="assessedFailed" type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" data-action="retry-assessed" @click="loadAssessed"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitFunding.dim.retry') }}</button></p>
     <p v-if="detail.assessed" class="mt-4 border-t border-neutral-100 pt-3 text-sm" data-section="assessed" :data-state="detail.assessed.state"><span class="text-neutral-500">{{ t('nonprofitFunding.work.assessed') }}</span><span v-if="detail.assessed.cents !== null" class="ml-2 font-mono tabular-nums">{{ money(detail.assessed.cents) }}</span>
      <span class="ml-2" :class="['same', 'shared'].includes(detail.assessed.state) ? 'text-neutral-600' : 'text-warning-700'">{{ t(`nonprofitFunding.work.assessed_${assessedText(detail.assessed)}`, { amount: money(detail.assessed.expected_cents) }) }}{{ detail.assessed.shared ? ' ' + t('nonprofitFunding.work.assessed_shared') : '' }}</span></p>
     <div v-if="detail.assessed?.extra?.count" class="mt-2 text-sm text-warning-700" data-section="assessed-extra"><p>{{ t('nonprofitFunding.work.assessedExtra', { count: detail.assessed.extra.count, amount: money(detail.assessed.extra.cents) }) }}</p>
      <ul class="list-disc pl-5"><li v-for="row in detail.assessed.extra.rows" :key="row.line_id">{{ [formatDate(row.date), row.document_no, row.account_code, row.description].filter(Boolean).join(' · ') }} · <span class="whitespace-nowrap font-mono tabular-nums">{{ money(row.cents) }}</span></li></ul></div>
    </section>

    <section :class="card" data-section="work-incomes-card">
     <h3 :class="cardTitle">{{ t('nonprofitFunding.work.incomes') }}</h3>
     <p v-if="!detail.incomes.length" class="px-5 pb-4 text-sm text-neutral-500" data-section="work-no-income">{{ t('nonprofitFunding.work.noIncome') }}</p>
     <template v-else>
      <div class="hidden overflow-x-auto md:block">
       <table class="w-full text-sm" data-section="work-incomes">
        <thead class="bg-neutral-50 text-xs uppercase tracking-wide text-neutral-500"><tr>
         <th scope="col" :class="th">{{ t('common.date') }}</th><th scope="col" :class="th">{{ t('nonprofitFunding.work.colDocument') }}</th><th scope="col" :class="th">{{ t('nonprofitFunding.work.colAccount') }}</th>
         <th scope="col" :class="thRight">{{ t('common.amount') }}</th><th scope="col" :class="th">{{ t('nonprofitFunding.work.state') }}</th><th scope="col" :class="thRight"><span class="sr-only">{{ t('common.actions') }}</span></th>
        </tr></thead>
        <tbody class="divide-y divide-neutral-100">
         <tr v-for="i in detail.incomes" :key="i.id" class="align-top" :data-income="i.id">
          <td class="whitespace-nowrap px-4 py-2.5 tabular-nums">{{ formatDate(i.entry_date) }}</td>
          <td class="px-4 py-2.5">{{ i.document_no || '—' }}<span v-if="i.confirmed_source_key" class="block text-xs text-neutral-500">{{ t('nonprofitFunding.work.inConfirmed') }}</span><span v-if="i.state === 'changed' && i.review_reason" class="block text-xs text-warning-700">{{ t(`nonprofitFunding.work.reason_${i.review_reason}`) }}</span></td>
          <td class="whitespace-nowrap px-4 py-2.5 font-mono">{{ i.account_code }}</td>
          <td class="whitespace-nowrap px-4 py-2.5 text-right font-mono tabular-nums">{{ money(i.amount_cents) }}</td>
          <td class="px-4 py-2.5"><span :class="stateClass(i.state)" :data-state="i.state">{{ t(`nonprofitFunding.work.state_${i.state}`) }}</span></td>
          <td class="px-4 py-2"><div class="flex justify-end gap-2"><button v-for="b in rowActions(i, true)" :key="b.key" type="button" :class="[b.cls, 'whitespace-nowrap']" :disabled="busy" :data-action="b.key" @click="b.run"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS[b.icon]" /></svg>{{ b.label }}</button></div></td>
         </tr>
        </tbody>
       </table>
      </div>
      <ul class="divide-y divide-neutral-100 md:hidden" data-section="work-incomes-cards">
       <li v-for="i in detail.incomes" :key="i.id" class="space-y-2 px-4 py-3 text-sm">
        <div class="flex flex-wrap items-start justify-between gap-2"><span class="tabular-nums">{{ formatDate(i.entry_date) }} · {{ i.document_no || '—' }} · <span class="font-mono">{{ i.account_code }}</span></span><span :class="stateClass(i.state)">{{ t(`nonprofitFunding.work.state_${i.state}`) }}</span></div>
        <div class="font-mono tabular-nums">{{ money(i.amount_cents) }}</div>
        <p v-if="i.confirmed_source_key" class="text-xs text-neutral-500">{{ t('nonprofitFunding.work.inConfirmed') }}</p>
        <p v-if="i.state === 'changed' && i.review_reason" class="text-xs text-warning-700">{{ t(`nonprofitFunding.work.reason_${i.review_reason}`) }}</p>
        <div v-if="rowActions(i, true).length" class="flex flex-wrap gap-2"><button v-for="b in rowActions(i, true)" :key="b.key" type="button" :class="[b.cls, 'whitespace-nowrap']" :disabled="busy" @click="b.run"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS[b.icon]" /></svg>{{ b.label }}</button></div>
       </li>
      </ul>
     </template>
    </section>

    <section :class="card" data-section="work-costs-card">
     <h3 :class="cardTitle">{{ t(fromDimensions ? 'nonprofitFunding.dim.costs' : 'nonprofitFunding.work.costs') }}</h3>
     <p class="-mt-1 px-5 pb-3 text-xs text-neutral-500">{{ t(fromDimensions ? 'nonprofitFunding.dim.costsHelp' : 'nonprofitFunding.work.capacityNote') }}</p>
     <template v-if="fromDimensions">
      <div v-if="costs === 'failed'" role="alert" class="mx-5 mb-4 flex flex-wrap items-center justify-between gap-2" :class="errorBox" data-section="costs-error"><span>{{ t('nonprofitFunding.dim.costsFailed') }} {{ costsError }}</span><button type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" data-action="retry-costs" @click="loadCosts"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitFunding.dim.retry') }}</button></div>
      <p v-else-if="detail.costs_pending" role="status" class="px-5 pb-4 text-sm text-neutral-500" data-section="costs-loading">{{ t('nonprofitFunding.dim.loadingCosts') }}</p>
      <p v-else-if="!detail.groups?.length" class="px-5 pb-4 text-sm text-neutral-500" data-section="work-no-groups">{{ t('nonprofitFunding.dim.noCosts') }}<button v-if="canManage && detailEditable" type="button" :class="[btnOutlineSm('neutral'), 'mt-2 flex whitespace-nowrap']" :disabled="busy" data-action="edit-conditions" @click="editSource"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.edit" /></svg>{{ t('nonprofitFunding.work.editSource') }}</button></p>
      <FundingGroups v-if="detail.groups?.length" :class="costs === 'loading' ? 'opacity-60' : ''" :groups="detail.groups" :editable="detailEditable" :busy="busy || costs === 'loading'" @amount="openManual" @remove="g => { reason = ''; dialog = { kind: 'remove-manual', group: g } }" @source="open" />
     </template>
     <p v-else-if="!detail.allocations.length" class="px-5 pb-4 text-sm text-neutral-500" data-section="work-no-costs">{{ t('nonprofitFunding.work.noCosts') }}</p>
     <template v-else>
      <div class="hidden overflow-x-auto md:block">
       <table class="w-full text-sm" data-section="work-allocations">
        <thead class="bg-neutral-50 text-xs uppercase tracking-wide text-neutral-500"><tr>
         <th scope="col" :class="th">{{ t('common.date') }}</th><th scope="col" :class="th">{{ t('nonprofitFunding.work.colDocument') }}</th><th scope="col" :class="th">{{ t('nonprofitFunding.work.colAccount') }}</th>
         <th scope="col" :class="th">{{ t('common.description') }}</th><th scope="col" :class="thRight">{{ t('nonprofitFunding.work.allocated') }}</th><th scope="col" :class="thRight">{{ t('nonprofitFunding.work.colLineAmount') }}</th>
         <th scope="col" :class="th">{{ t('nonprofitFunding.work.state') }}</th><th scope="col" :class="thRight"><span class="sr-only">{{ t('common.actions') }}</span></th>
        </tr></thead>
        <tbody class="divide-y divide-neutral-100">
         <tr v-for="a in detail.allocations" :key="a.id" class="align-top" :data-allocation="a.id">
          <td class="whitespace-nowrap px-4 py-2.5 tabular-nums">{{ formatDate(a.entry_date) }}</td>
          <td class="whitespace-nowrap px-4 py-2.5">{{ a.document_no || '—' }}</td>
          <td class="whitespace-nowrap px-4 py-2.5 font-mono">{{ a.account_code }}</td>
          <td class="min-w-[14rem] px-4 py-2.5">
           <span v-if="a.line?.description" class="block break-words">{{ a.line.description }}</span>
           <span v-if="a.note" class="block text-xs text-neutral-500">{{ a.note }}</span>
           <span v-if="a.payment_state" class="block text-xs text-neutral-500">{{ t(`nonprofitFunding.work.payment_${a.payment_state}`) }}</span>
           <span v-if="a.state === 'changed' && a.review_reason" class="block text-xs text-warning-700" data-reason="review">{{ t(`nonprofitFunding.work.reason_${a.review_reason}`) }}</span>
           <span v-if="assessedNote(a.assessed_cents, a.amount_cents)" class="block text-xs text-neutral-600" data-note="assessed">{{ assessedNote(a.assessed_cents, a.amount_cents) }}</span>
           <span v-if="a.confirmed_source_key" class="block text-xs text-warning-700" data-warning="confirmed">{{ t('nonprofitFunding.work.costInConfirmed') }}</span>
          </td>
          <td class="whitespace-nowrap px-4 py-2.5 text-right font-mono font-medium tabular-nums">{{ money(a.amount_cents) }}</td>
          <td class="whitespace-nowrap px-4 py-2.5 text-right font-mono tabular-nums text-neutral-500">{{ money(a.line_amount_cents) }}</td>
          <td class="px-4 py-2.5"><span :class="stateClass(a.state)" :data-state="a.state">{{ t(`nonprofitFunding.work.state_${a.state}`) }}</span></td>
          <td class="px-4 py-2"><div class="flex justify-end gap-2"><button v-for="b in rowActions(a, false)" :key="b.key" type="button" :class="[b.cls, 'whitespace-nowrap']" :disabled="busy" :data-action="b.key" @click="b.run"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS[b.icon]" /></svg>{{ b.label }}</button></div></td>
         </tr>
        </tbody>
       </table>
      </div>
      <ul class="divide-y divide-neutral-100 md:hidden" data-section="work-allocations-cards">
       <li v-for="a in detail.allocations" :key="a.id" class="space-y-2 px-4 py-3 text-sm">
        <div class="flex flex-wrap items-start justify-between gap-2"><span class="tabular-nums">{{ formatDate(a.entry_date) }} · {{ a.document_no || '—' }} · <span class="font-mono">{{ a.account_code }}</span></span><span :class="stateClass(a.state)">{{ t(`nonprofitFunding.work.state_${a.state}`) }}</span></div>
        <p v-if="a.line?.description" class="break-words">{{ a.line.description }}</p>
        <div class="font-mono tabular-nums"><span class="font-medium">{{ money(a.amount_cents) }}</span> <span class="text-neutral-500">/ {{ money(a.line_amount_cents) }}</span></div>
        <p v-if="a.note" class="text-xs text-neutral-500">{{ a.note }}</p>
        <p v-if="a.payment_state" class="text-xs text-neutral-500">{{ t(`nonprofitFunding.work.payment_${a.payment_state}`) }}</p>
        <p v-if="a.state === 'changed' && a.review_reason" class="text-xs text-warning-700">{{ t(`nonprofitFunding.work.reason_${a.review_reason}`) }}</p>
        <p v-if="assessedNote(a.assessed_cents, a.amount_cents)" class="text-xs text-neutral-600" data-note="assessed">{{ assessedNote(a.assessed_cents, a.amount_cents) }}</p>
        <p v-if="a.confirmed_source_key" class="text-xs text-warning-700">{{ t('nonprofitFunding.work.costInConfirmed') }}</p>
        <div v-if="rowActions(a, false).length" class="flex flex-wrap gap-2"><button v-for="b in rowActions(a, false)" :key="b.key" type="button" :class="[b.cls, 'whitespace-nowrap']" :disabled="busy" @click="b.run"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS[b.icon]" /></svg>{{ b.label }}</button></div>
       </li>
      </ul>
     </template>
     <div v-if="detail.allocations_page > 1 || detail.allocations_more || detail.groups_more" class="flex flex-wrap gap-2 border-t border-neutral-100 px-4 py-3" data-section="work-allocations-pages"><button type="button" :class="btnOutlineSm('neutral')" :disabled="busy || costs === 'loading' || detail.allocations_page <= 1" data-action="allocations-prev" @click="allocationsPage(-1)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.chevronLeft" /></svg>{{ t('nonprofitFunding.work.prev') }}</button><button type="button" :class="btnOutlineSm('neutral')" :disabled="busy || costs === 'loading' || !(detail.allocations_more || detail.groups_more)" data-action="allocations-next" @click="allocationsPage(1)">{{ t('nonprofitFunding.work.next') }}<svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.chevronRight" /></svg></button></div>
    </section>

    <details :class="card" data-section="work-history">
     <summary :class="[cardTitle, 'cursor-pointer pb-4']">{{ t('nonprofitFunding.work.history') }}</summary>
     <p v-if="!detail.history.length" class="px-5 pb-4 text-sm text-neutral-500">{{ t('nonprofitFunding.work.historyEmpty') }}</p>
     <div v-else class="overflow-x-auto">
      <table class="w-full text-sm">
       <thead class="bg-neutral-50 text-xs uppercase tracking-wide text-neutral-500"><tr>
        <th scope="col" :class="th">{{ t('common.date') }}</th><th scope="col" :class="th">{{ t('nonprofitFunding.work.colActor') }}</th><th scope="col" :class="th">{{ t('nonprofitFunding.work.colAction') }}</th><th scope="col" :class="th">{{ t('nonprofitFunding.reason') }}</th>
       </tr></thead>
       <tbody class="divide-y divide-neutral-100">
        <tr v-for="h in detail.history" :key="h.id" class="align-top">
         <td class="whitespace-nowrap px-4 py-2.5 tabular-nums">{{ formatDateTime(h.created_at) }}</td>
         <td class="px-4 py-2.5">{{ h.actor || '—' }}</td>
         <td class="px-4 py-2.5">{{ t(`nonprofitFunding.work.action_${h.action}`) }}</td>
         <td class="min-w-[12rem] break-words px-4 py-2.5">{{ h.reason || '' }}</td>
        </tr>
       </tbody>
      </table>
     </div>
    </details>
   </section>
  </template>

  <Modal v-if="dialog" :title="dialogTitle" width-class="max-w-3xl" :dirty="dirty" @close="close">
   <div class="space-y-4" :data-dialog="dialog.kind">
    <p v-if="alertText" role="alert" :class="errorBox" data-section="dialog-error">{{ alertText }}</p>

    <div v-if="dialog.kind === 'source' && (preview || previewing)" class="space-y-4" data-section="source-preview">
     <p v-if="previewNotice" role="status" class="text-sm text-warning-700" data-section="preview-notice">{{ previewNotice }}</p>
     <p v-if="previewing" role="status" class="flex items-center gap-2 text-sm text-neutral-500" data-section="preview-loading"><svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitFunding.dim.previewing') }}</p>
     <p v-if="preview" class="text-xs text-neutral-500" data-section="preview-time">{{ t('nonprofitFunding.dim.previewMoment') }}</p>
     <!-- Při obnově náhledu by nové kliknutí zahodilo dosavadní rozhodnutí, při ukládání by se už neuložilo. -->
     <fieldset v-if="preview" :disabled="refreshing || busy"><FundingChangePreview :preview="preview" :decisions="decisions" :blocked="blockedLink" @decide="decide" /></fieldset>
     <p v-if="undecided" class="text-sm text-warning-700" data-section="undecided">{{ t('nonprofitFunding.dim.undecided', { count: undecided }) }}</p>
     <button v-else-if="preview && !previewing && !previewReady" type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" data-action="retry-preview" @click="decide(decisions)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitFunding.dim.retry') }}</button>
    </div>

    <div v-else-if="dialog.kind === 'source' && form" class="grid gap-3 sm:grid-cols-2">
     <label :class="formLabel">{{ t('nonprofitFunding.providerSearch') }}<span class="flex gap-2"><input v-model="providerSearch" :class="input" data-field="provider-search" @keydown.enter.prevent="loadChoices" /><button type="button" :class="btnOutlineSm('neutral')" @click="loadChoices"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.search" /></svg>{{ t('nonprofitFunding.search') }}</button></span></label>
     <label :class="formLabel">{{ t('nonprofitFunding.provider') }}<select v-model.number="form.provider_id" :class="input" data-field="provider"><option :value="0">{{ t('nonprofitFunding.choose') }}</option><option v-if="form.provider_id && !choices?.providers.some(p => p.id === form!.provider_id)" :value="form.provider_id">{{ providerLabel }}</option><option v-for="p in choices?.providers || []" :key="p.id" :value="p.id">{{ p.label }}</option></select><span v-if="choices?.providers_more" class="text-xs text-neutral-500">{{ t('nonprofitFunding.narrowSearch') }}</span></label>
     <label :class="formLabel">{{ t('nonprofitFunding.name') }}<input v-model="form.title" :class="input" maxlength="255" data-field="title" /></label>
     <label :class="formLabel">{{ t('nonprofitFunding.work.kind') }}<select v-model="form.kind" :class="input" data-field="kind"><option v-for="k in kinds" :key="k" :value="k">{{ t(`nonprofitFunding.kind_${k}`) }}</option></select></label>
     <label :class="formLabel">{{ t('nonprofitFunding.work.contract') }}<input v-model="form.contract_ref" :class="input" maxlength="100" data-field="contract" /></label>
     <label :class="formLabel">{{ t('nonprofitFunding.budget') }}<input v-model="budget" inputmode="decimal" :class="input" data-field="budget" /></label>
     <label :class="formLabel">{{ t('nonprofitFunding.validFrom') }}<DateInput v-model="form.valid_from" :class="dateInput" required data-field="from" /></label>
     <label :class="formLabel">{{ t('nonprofitFunding.validTo') }}<DateInput v-model="form.valid_to" :class="dateInput" required data-field="to" /></label>
     <div v-if="!conditions.action.length" :class="formLabel">{{ t('nonprofitFunding.activities') }}<MultiSelectFilter data-field="activities" :model-value="form.activity_kind_ids.map(String)" :options="activityOptions" :label="t('nonprofitFunding.work.anyActivity')" :active-label="t('nonprofitFunding.activities')" @update:model-value="v => { form!.activity_kind_ids = v.map(Number) }" /></div>
     <div :class="formLabel">{{ t('nonprofitFunding.accounts') }}<MultiSelectFilter data-field="accounts" :model-value="form.account_prefixes" :options="accountOptions" :label="t('nonprofitFunding.work.anyAccount')" :active-label="t('nonprofitFunding.accounts')" @update:model-value="v => { form!.account_prefixes = [...v] }" /></div>
     <label v-if="choices?.confirmed_sources.length" :class="[formLabel, 'sm:col-span-2']">{{ t('nonprofitFunding.work.legacy') }}<select v-model="form.legacy_source_key" :class="input" data-field="legacy"><option :value="null">{{ t('nonprofitFunding.work.noLegacy') }}</option><option v-for="c in choices.confirmed_sources" :key="c.key" :value="c.key">{{ c.label }}</option></select></label>
     <FundingConditionsForm v-model="conditions" class="sm:col-span-2" :accounts="accountOptions" />
     <FundingItemsForm v-model="items" class="sm:col-span-2" :accounts="accountOptions" />
     <label v-if="editingSource" :class="[formLabel, 'sm:col-span-2']">{{ t('nonprofitFunding.reason') }}<textarea v-model="reason" :class="textarea" data-field="reason" /></label>
    </div>

    <template v-else-if="dialog.kind === 'costs' || dialog.kind === 'incomes'">
     <p class="text-sm text-neutral-500">{{ t(dialog.kind === 'incomes' ? 'nonprofitFunding.work.incomeHelp' : fromDimensions ? 'nonprofitFunding.dim.pickHelp' : 'nonprofitFunding.work.costsHelp') }}</p>
     <div class="flex flex-wrap items-end gap-2"><label :class="[formLabel, 'min-w-48 flex-1']">{{ t('nonprofitFunding.search') }}<input v-model="candidateSearch" :class="input" data-field="candidate-search" @keydown.enter.prevent="searchCandidates" /></label><button type="button" :class="btnOutlineSm('neutral')" data-action="search-candidates" @click="searchCandidates"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.search" /></svg>{{ t('nonprofitFunding.search') }}</button></div>
     <p v-if="!busy && !candidates.length && (!offer || offer.state === 'done')" class="rounded-lg border border-neutral-200 p-4 text-sm text-neutral-500" data-section="no-candidates">{{ t(offer ? 'nonprofitFunding.dim.noFreeCost' : 'nonprofitFunding.work.noCandidates') }}</p>
     <ul v-else-if="candidates.length" class="max-h-96 divide-y divide-neutral-100 overflow-y-auto rounded-lg border border-neutral-200" data-section="candidates">
      <li v-for="row in candidates" :key="row.id" class="flex flex-wrap items-center gap-3 p-2 text-sm" :data-line="row.id">
       <label class="flex min-w-0 flex-1 items-start gap-2"><input v-if="dialog.kind === 'incomes' || !fromDimensions" type="checkbox" :checked="row.id in picked" @change="togglePick(row)" /><span class="min-w-0">{{ lineLabel(row) }}<span v-if="row.description" class="block truncate text-xs text-neutral-500">{{ row.description }}</span><span v-if="dialog.kind === 'costs' && row.allocated_cents" class="block text-xs text-neutral-500">{{ t('nonprofitFunding.work.freeCapacity', { amount: money(row.capacity_cents ?? 0) }) }}</span><span v-if="row.confirmed_source_key" class="block text-xs text-warning-700">{{ t('nonprofitFunding.work.costInConfirmed') }}</span><span v-if="row.credit_notes" class="block text-xs text-warning-700" data-warning="credit-note">{{ t('nonprofitFunding.work.hasCreditNote') }}</span></span></label>
       <button v-if="dialog.kind === 'costs' && fromDimensions" type="button" :class="[btnOutlineSm('primary'), 'whitespace-nowrap']" :disabled="busy" data-action="pick-line" @click="openManualLine(row)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.edit" /></svg>{{ t('nonprofitFunding.dim.setManual') }}</button>
       <input v-if="dialog.kind === 'costs' && row.id in picked" v-model="picked[row.id]" inputmode="decimal" :class="[input, 'w-32']" :aria-label="t('nonprofitFunding.work.amount')" data-field="pick-amount" />
      </li>
     </ul>
     <div v-if="offer" class="flex flex-wrap items-center gap-2 text-sm text-neutral-500" data-section="offer">
      <span v-if="offer.state !== 'done' && offer.to" role="status">{{ t(offer.state === 'stopped' || offer.state === 'failed' ? 'nonprofitFunding.dim.searchedPartly' : 'nonprofitFunding.dim.searchedTo', { date: formatDate(offer.to) }) }}</span>
      <button v-if="offer.state === 'searching'" type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" data-action="stop-offer" @click="stopOffer"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.pause" /></svg>{{ t('nonprofitFunding.dim.stopSearch') }}</button>
      <button v-else-if="offer.next" type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" data-action="continue-offer" @click="continueOffer()"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.play" /></svg>{{ t(offer.state === 'paused' ? 'nonprofitFunding.dim.loadMore' : 'nonprofitFunding.dim.continueSearch') }}</button>
     </div>
     <div v-else class="flex flex-wrap gap-2"><button type="button" :class="btnOutlineSm('neutral')" :disabled="busy || candidatePage <= 1" @click="page(-1)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.chevronLeft" /></svg>{{ t('nonprofitFunding.work.prev') }}</button><button type="button" :class="btnOutlineSm('neutral')" :disabled="busy || !candidateMore" @click="page(1)">{{ t('nonprofitFunding.work.next') }}<svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.chevronRight" /></svg></button></div>
    </template>

    <template v-else-if="dialog.kind === 'manual'">
     <dl class="grid gap-3 text-sm sm:grid-cols-2" data-section="manual-facts">
      <div class="sm:col-span-2"><dt class="text-neutral-500">{{ t('nonprofitFunding.work.colDocument') }}</dt><dd>{{ dialog.group ? `${formatDate(dialog.group.date)} · ${groupDocument(dialog.group)} · ${dialog.group.account_code}` : lineLabel(dialog.line!) }}</dd></div>
      <div v-for="f in manualFacts" :key="f.label" :data-fact="f.label"><dt class="text-neutral-500">{{ t(`nonprofitFunding.dim.${f.label}`) }}</dt><dd class="font-mono tabular-nums">{{ money(f.cents) }}</dd><dd v-if="f.before !== null" class="text-xs text-warning-700" data-field="fact-before">{{ t('nonprofitFunding.dim.factBefore', { amount: money(f.before) }) }}</dd></div>
     </dl>
     <p v-if="manualOpen > 0" class="rounded-lg border border-warning-500/30 bg-warning-50 p-3 text-sm text-warning-700" data-section="manual-unresolved">{{ t('nonprofitFunding.dim.unresolvedHelp', { amount: money(-manualOpen) }) }}</p>
     <div class="grid gap-3 sm:grid-cols-2">
      <label :class="formLabel">{{ t('nonprofitFunding.dim.funded') }}<input v-model="amount" inputmode="decimal" :class="input" data-field="amount" /><span v-if="manualMax !== null" class="text-xs" :class="(fundingCentsOrZero(amount) ?? 0) > manualMax ? 'text-danger-600' : 'text-neutral-500'" data-field="manual-max">{{ t('nonprofitFunding.dim.max', { amount: money(manualMax) }) }}</span><span v-if="dialog.line" class="block text-xs" :class="manualEmptied ? 'text-warning-700' : 'text-neutral-500'" data-field="manual-total">{{ t(manualEmptied ? 'nonprofitFunding.dim.totalAgain' : 'nonprofitFunding.dim.totalHelp') }}</span></label>
      <label :class="formLabel">{{ t('nonprofitFunding.dim.action') }}<input v-model="actionAmount" inputmode="decimal" :class="input" :required="actionRequired" data-field="action-amount" /><span v-if="actionTooLow" class="text-xs text-danger-600" data-field="action-error">{{ t('nonprofitFunding.dim.actionTooLow') }}</span><span v-else class="text-xs" :class="actionRequired ? 'text-warning-700' : 'text-neutral-500'">{{ t(actionRequired ? 'nonprofitFunding.dim.actionRequired' : 'nonprofitFunding.dim.actionOptional') }}</span><span v-if="manualOtherAction" class="block text-xs text-warning-700" data-field="other-action">{{ manualOtherAction }}</span></label>
     </div>
     <p v-if="fundingCentsOrZero(amount) === 0" class="text-sm text-neutral-600" data-section="manual-zero">{{ t('nonprofitFunding.dim.zeroHelp') }}</p>
     <label :class="formLabel">{{ t('nonprofitFunding.reason') }}<input v-model="note" :class="input" maxlength="500" data-field="manual-reason" /><span v-if="manualOtherReason" class="text-xs text-warning-700" data-field="other-reason">{{ t('nonprofitFunding.dim.otherReason', { reason: manualOtherReason }) }}</span></label>
    </template>

    <template v-else-if="dialog.kind === 'remove-manual'">
     <p class="text-sm">{{ t('nonprofitFunding.dim.removeManualHelp', { amount: money(dialog.group.dimension_cents) }) }}</p>
     <label :class="formLabel">{{ t('nonprofitFunding.reason') }}<textarea v-model="reason" :class="textarea" data-field="reason" /></label>
    </template>

    <template v-else-if="dialog.kind === 'amount'">
     <p class="text-sm">{{ formatDate(dialog.allocation.entry_date) }} · {{ dialog.allocation.account_code }} · {{ money(dialog.allocation.line_amount_cents) }}</p>
     <label :class="formLabel">{{ t('nonprofitFunding.work.amount') }}<input v-model="amount" inputmode="decimal" :class="input" data-field="amount" /></label>
     <label :class="formLabel">{{ t('nonprofitFunding.work.note') }}<input v-model="note" :class="input" maxlength="500" data-field="note" /></label>
    </template>

    <template v-else-if="dialog.kind === 'relink'">
     <p class="text-sm text-neutral-500">{{ t('nonprofitFunding.work.relinkHelp') }}</p>
     <label :class="formLabel">{{ t('nonprofitFunding.work.line') }}<select v-model.number="relinkLine" :class="input" data-field="relink-line"><option v-for="line in dialog.link.relink_candidates || []" :key="line.id" :value="line.id">{{ lineLabel(line) }}</option></select></label>
     <label v-if="!dialog.income" :class="formLabel">{{ t('nonprofitFunding.work.amount') }}<input v-model="amount" inputmode="decimal" :class="input" data-field="amount" /></label>
    </template>

    <template v-else-if="dialog.kind === 'remove' || dialog.kind === 'cancel'">
     <p class="text-sm">{{ t(dialog.kind === 'cancel' ? 'nonprofitFunding.work.cancelHelp' : 'nonprofitFunding.work.removeHelp') }}</p>
     <label :class="formLabel">{{ t('nonprofitFunding.reason') }}<textarea v-model="reason" :class="textarea" data-field="reason" /></label>
    </template>
   </div>
   <DialogActions :actions="dialogActions" />
  </Modal>
  <FundingPackageDialog v-if="packageSource" :title="packageSource.title" :launch="o => api.startPackage(supplier, packageSource!.period_id, packageSource!.id, o)" @close="packageSource = null" />
 </div>
</template>
