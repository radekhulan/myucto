<script setup lang="ts">
import { computed, nextTick, onMounted, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { apiErrorMessage } from '@/api/errors'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { DimensionValue } from '@/api/dimensions'
import type {
  J6AssessmentHistoryPage, J6AssessmentSummary, J6CurrentSourceHeader, J6DecisionRow, J6LineContext, J6DraftEnvelope,
  J6DraftOpenRequest, J6LegalProfileStatus, J6PreviewKind, J6ConfirmRequest,
  J6PreviewPage, J6PreviewReceipt, J6ProfileKind, J6TaxDecision, J6CurrentDraft, J6DraftAction, J6JointChange,
  J6DraftSourcePage, J6SourceFilter,
} from '@/api/nonprofitTaxJ6Types'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import StepListLayout from '@/components/ui/StepListLayout.vue'
import StepPanel from '@/components/ui/StepPanel.vue'
import ToggleSwitch from '@/components/ui/ToggleSwitch.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { useToast } from '@/composables/useToast'
import { formInput, formTextarea, formLabel } from '@/components/ui/formStyles'
import J6ActivitiesPanel from './J6ActivitiesPanel.vue'
import J6CarryProposals from './J6CarryProposals.vue'
import J6DecisionEditor from './J6DecisionEditor.vue'
import J6DraftRestorePanel from './J6DraftRestorePanel.vue'
import J6FundingPanel from './J6FundingPanel.vue'
import J6HistoryPanel from './J6HistoryPanel.vue'
import J6JointChangeNotice from './J6JointChangeNotice.vue'
import { useTabList } from '@/composables/useTabList'
import J6PeriodFundingMissing from './J6PeriodFundingMissing.vue'
import J6PreviewTables from './J6PreviewTables.vue'
import J6SourceFindings from './J6SourceFindings.vue'
import J6PeriodRecordsPanel from './J6PeriodRecordsPanel.vue'
import J6SourceGroups from './J6SourceGroups.vue'
import J6SourceTable from './J6SourceTable.vue'
import { journalEntryLink } from '@/utils/journalSourceLink'
import { mergeJ6Envelope } from './j6Envelope'
import { ACTIVITY_KIND_FIELD, dateLabel, journalLineLabel, loadActivityKinds, regimeLabel, titleLabel } from './j6Labels'
import { contextMap, sourceFilterToQuery, type J6SourceView } from './j6SourceView'
import type { J6GroupBlock } from './j6SourceGroups'
import type { NonprofitTaxDraftState, NonprofitTaxGroupsState, NonprofitTaxProfileState, NonprofitTaxStepAction, NonprofitTaxStepPlace } from './nonprofitTaxSteps'
import { nonprofitTaxAssessmentState } from './nonprofitTaxSteps'
import { useJ6SourceGroups } from './useJ6SourceGroups'
import type { J6WorkspaceProgress } from './j6WorkspaceProgress'

const props = defineProps<{ supplierId: number; periodId: number; canManage: boolean; reloadKey: number; showFindings?: boolean; showBulk?: boolean; /** Seznam kroků ví, že náhled teď server odmítne. */ previewBlocked?: boolean }>()
/** Stav pro box „Postup“; null = přehled se načítá nebo selhal. */
const emit = defineEmits<{ progress: [state: J6WorkspaceProgress | null] }>()
defineSlots<{ progress?(): unknown }>()
const { t, te, locale } = useI18n()
const toast = useToast()
const lang = computed(() => locale.value)
const PAGE_LIMIT = 100
const PREVIEW_KINDS: J6PreviewKind[] = ['result', 'activity', 'decision', 'coverage', 'usage', 'funding_reference', 'funding_history']
const TABS = ['source', 'decisions', 'activities', 'pools', 'links', 'preview', 'history'] as const
type Tab = 'source' | 'decisions' | 'activities' | 'pools' | 'links' | 'preview' | 'history'

const loading = ref(false)
/** Akce samotné plochy. Panely drží vlastní příznaky, aby konec jednoho neuvolnil plochu během zápisu druhého. */
const working = ref(false)
const childActing = ref(false)
const restoreBusy = ref(false)
const proposalsBusy = ref(false)
const recordsBusy = ref(false)
const error = ref('')
/** Pole rozhodnutí, ke kterému server poslední chybu přiřadil (`error.field`); editor ji ukáže u pole místo obecného boxu. */
const errorField = ref<{ field: string; source_id: string | null } | null>(null)
/** Řádek chyby má druh činnosti bez doložení v konceptu: nabídnout záložku Činnosti. */
const undeclaredActivity = ref(false)
/** Kód poslední chyby serveru; editor podle něj nezopakuje chybu, kterou už ukazuje u pole (zastaralá nabídka přijetí). */
const errorCode = ref<string | null>(null)
/** Řádek společné alokace, který v deníku nesouhlasí s alokací (409 nonprofit_tax_joint_changed s `error.joint`). */
const jointChange = ref<J6JointChange | null>(null)
/** Zápis řádku, který hláška pojmenovala dokladem: proklik pod hláškou. */
const errorEntry = ref<number | null>(null)
const stale = ref(false)
/** Revize, její shoda s profilem, profil nebo stav období se změnily na jiné stránce. Formuláře zůstanou, akce plochy čekají na Obnovit přehled. */
const changedElsewhere = ref(false)
const outdatedView = computed(() => stale.value || changedElsewhere.value)
const current = ref<J6CurrentSourceHeader | null>(null)
const envelope = ref<J6DraftEnvelope | null>(null)
const history = ref<J6AssessmentHistoryPage>({ head: { assessment_id: null, revision_no: 0, status: null, legal_status: null }, rows: [], after: null })
const latest = ref<J6AssessmentSummary | null>(null)
/** Nové načtení přehledu vrátí panel historie na začátek (kurzor, rozepsaná akce, otevřený důkaz). */
const historyKey = ref(0)
const active = ref<Tab>('source')
const profileKind = ref<J6ProfileKind | ''>('')
const profileEvidence = ref('')
const entityKind = ref('')
const manualMethod = ref(false)
const methodBasis = ref('')
const methodEvidence = ref('')
const legalProfile = ref<J6LegalProfileStatus | null>(null)
// Stav profilu je načtený; bez něj nejde poznat, zda postavení převezme server.
const legalKnown = ref(false)
// Panel obnovy konceptu (#451) otevřený uživatelem nebo radou v pruhu stavu.
const restoreOpen = ref(false)
// Dostupnost akcí bez konceptu (založení) podle serveru.
const noDraftActions = ref<J6CurrentDraft['actions'] | null>(null)

/** Řádky zobrazené stránky podkladů (tabulka je hlásí po každém načtení); editor rozhodnutí z nich bere zdroj. */
const sourceViewList = ref<J6SourceView[]>([])
/** Změna klíče tabulku podkladů znovu připojí: nová stránka od začátku se stejným filtrem z URL. */
const sourceKey = ref(0)
const sourceTable = ref<InstanceType<typeof J6SourceTable> | null>(null)
/** Podklad po řádcích, nebo po skupinách (rozhodnutí skupiny jednou šablonou). */
const SOURCE_MODES = ['rows', 'groups'] as const
const sourceMode = ref<(typeof SOURCE_MODES)[number]>('rows')
/** Probíhá ověření nebo zápis skupiny: obnova přehledu (návrat do záložky) počká na jeho konec. */
const groupRunning = ref(false)
const busy = computed(() => working.value || groupRunning.value || childActing.value || restoreBusy.value || proposalsBusy.value || recordsBusy.value)
/** Otevřený panel skupiny drží šablonu i hlášku zastaveného zápisu: přehled počká na jeho zavření. */
const groupOpen = ref(false)
let overviewPending = false
/** Přehled se po odmítnutém zápisu nenačetl, aby zůstal rozepsaný formulář; řekne to pruh, dokud se přehled nenačte. */
const overviewHeld = ref(false)
const restoreWriting = ref(false)
const proposalsWriting = ref(false)
const recordsWriting = ref(false)
/** Běžící zápis panelu činností, financování, historie, editoru, obnovy nebo návrhů: odpojená komponenta by výsledek zápisu ani chybu neohlásila. */
const childWriting = computed(() => childActing.value || restoreWriting.value || proposalsWriting.value || recordsWriting.value)
const sameContext = () => loadedContext === props.supplierId + ':' + props.periodId
function childBusy(value: boolean) {
  childActing.value = value
  childWritingChanged()
}
function restoreWritingChanged(value: boolean) {
  restoreWriting.value = value
  childWritingChanged()
}
function proposalsWritingChanged(value: boolean) {
  proposalsWriting.value = value
  childWritingChanged()
}
function recordsWritingChanged(value: boolean) {
  recordsWriting.value = value
  childWritingChanged()
}
function childWritingChanged() {
  // Editor uvolní plochu těsně před předáním výsledku: přehled načíst až po něm.
  if (!childWriting.value && (overviewPending || overviewHeld.value)) void nextTick(overviewAfterWrite)
}
/** Odmítnutý zápis: načtení přehledu by smazalo hlášku i rozepsaný formulář. V jiném období se panel zavře a hlášku převezme toast. */
function overviewAfterWrite() {
  // Výsledek zápisu si přehled mezitím vyžádal sám (odvolání posouzení).
  if (!overviewPending && !overviewHeld.value) return
  if (error.value && sameContext()) {
    overviewPending = false
    overviewHeld.value = true
    return recheckDraft()
  }
  if (error.value) toast.error(lateMessage(error.value, leftPeriod()))
  void requestOverview()
}
/** Konec zápisu nebo zavření panelu skupiny. U zastaralé plochy načtení nabízí její pruh, automatické by smazalo důvod. */
function overviewAfterGroup() {
  if (!overviewPending || groupRunning.value) return
  if (sameContext() && groupOpen.value) return
  if (sameContext() && stale.value) { overviewPending = false; return }
  void requestOverview()
}
/** Proč teď přehled nejde načíst znovu; stejný důvod ukáže lišta i box Postup. */
function refreshBlock(): string | undefined {
  return busy.value || childWriting.value || groupRunning.value ? t('nonprofitTaxJ6.refreshAfterWrite') : groupOpen.value ? t('nonprofitTaxJ6.refreshAfterGroup') : undefined
}
/** Nové načtení odpojí panely i editor, proto počká na konec zápisu a na zavření panelu skupiny. */
function requestOverview() {
  if (groupRunning.value || childWriting.value || (groupOpen.value && sameContext())) { overviewPending = true; return }
  overviewPending = false
  return loadOverview()
}
/**
 * Akce plochy patří období a načtení přehledu, ve kterém začala. Pozdní odpověď jiného období se zahodí; načetl-li se mezitím
 * přehled téhož období, mohl číst koncept ještě před zápisem a načte se znovu.
 */
function actionScope() {
  const from = leftPeriod(props.supplierId)
  const supplier = props.supplierId
  const period = props.periodId
  const run = overviewRun
  const foreign = () => supplier !== props.supplierId || period !== props.periodId
  const reloaded = () => foreign() || run !== overviewRun
  return { foreign, reloaded, from, late: () => {
    if (!reloaded()) return false
    if (!foreign()) void requestOverview()
    return true
  } }
}
/** Chyba zápisu období, které už na ploše není: hláška plochy patří novému období. */
function reportLate(value: unknown, from: J6LeftPeriod) {
  const code = codeOf(value)
  toast.error(lateMessage(code && knownErrors.has(code) ? t('nonprofitTaxJ6.errors.' + code) : apiErrorMessage(value), from))
}
/** Opuštěné období pro hlášku: firma a rok podkladů, které plocha ukazuje (po změně období ještě předchozí). */
interface J6LeftPeriod { supplier: number; year: number | null }
function leftPeriod(supplier = Number(loadedContext.split(':')[0])): J6LeftPeriod {
  return { supplier, year: current.value?.header.period?.fiscal_year ?? null }
}
function lateMessage(message: string, from: J6LeftPeriod): string {
  if (from.year === null) return message
  return t(from.supplier === props.supplierId ? 'nonprofitTaxJ6.lateError' : 'nonprofitTaxJ6.lateErrorCompany', { year: from.year, message })
}
/** Hláška skupinového zápisu přerušeného odchodem. Období se bere na začátku zápisu; volání projde i po odpojení panelu. */
function groupLeaveReport() {
  const from = leftPeriod()
  return (message: string) => { toast.error(lateMessage(message, from)) }
}
const route = useRoute()
const router = useRouter()
const decisions = ref<J6DecisionRow[]>([])
/** Doklad a popis řádků seznamu rozhodnutí podle současného deníku (ze stránky rozhodnutí). */
const decisionLines = ref<Record<string, J6LineContext>>({})
const collectionAfter = ref<string | null>(null)
/** Prázdný seznam znamená „žádná rozhodnutí“ jen po úspěšném načtení. */
const collectionState = ref<'none' | 'loading' | 'loaded' | 'failed'>('none')
// Starší odpověď nesmí přepsat novější stránku (smazaný řádek by se vrátil).
let collectionRequest = 0
const collectionCursor = ref<string | null>(null)
const collectionBack = ref<(string | null)[]>([])

/** Řádek otevřený v editoru rozhodnutí (boční panel nad podklady); null = editor zavřený. */
const editorTarget = ref<{ source_id: string; payload: J6TaxDecision | null; view: J6SourceView | null; prefilled?: boolean } | null>(null)

const activityKinds = ref<DimensionValue[]>([])
const preview = ref<J6PreviewReceipt | null>(null)
const previewKind = ref<J6PreviewKind>('result')
const previewPage = ref<J6PreviewPage | null>(null)
const previewPageNo = ref(0)
let previewPageRequest = 0
const reason = ref('')
const acknowledged = ref(false)
/** Potvrzení běží na serveru desítky sekund bez průběžné odpovědi. */
const confirming = ref(false)
/** Souhlas s uloženými fondy a vazbami, které koncept nepoužívá; platí jen pro seznam zobrazeného náhledu. */
const unusedAccepted = ref(false)
const unused = computed(() => preview.value?.missing_funding?.count ? preview.value.missing_funding : null)
const confirmRetry = ref<{ draftId: number; body: J6ConfirmRequest } | null>(null)

const draft = computed(() => envelope.value?.draft ?? null)
/** Konec období: k tomuto datu nabízejí filtry podkladů účty. */
const periodEnd = computed(() => current.value?.header.period?.ends_on ?? null)
/** Nadpis odlišný od obrazovky DPPO a položky menu: posouzení J6 a období, za které se dělá. */
const heading = computed(() => {
  const period = current.value?.header.period
  return period
    ? t('nonprofitTaxJ6.workspaceTitlePeriod', { from: dateLabel(locale.value, period.starts_on), to: dateLabel(locale.value, period.ends_on) })
    : t('nonprofitTaxJ6.workspaceTitle')
})
const mainTabs = useTabList('j6-tabs', () => TABS, () => active.value, tab => { void selectTab(tab) })
const previewTabs = useTabList('j6-preview', () => PREVIEW_KINDS, () => previewKind.value, selectPreviewKind)
/** Přepínač podkladu po řádcích / po skupinách stejnými záložkami jako sousední části plochy. */
const sourceTabs = useTabList('j6-source-mode', () => SOURCE_MODES, () => sourceMode.value, selectSourceMode)
function selectSourceMode(mode: (typeof SOURCE_MODES)[number]) {
  // Přepnutí by odpojilo souhrn skupin a uprostřed zápisu ukončilo smyčku dávek.
  if (groupRunning.value) return
  sourceMode.value = mode
}
/** Záložky stejným stylem jako sousední obrazovky (podtržená aktivní záložka, vzor Časové rozlišení). */
function tabClass(selected: boolean): string {
  return selected ? 'border-primary-600 font-medium text-primary-700' : 'border-transparent text-neutral-600 hover:text-neutral-900'
}
const capabilities = computed(() => envelope.value?.capabilities ?? null)
const rulesChanged = computed(() => capabilities.value?.reason_code === 'nonprofit_tax_draft_rules_changed')
const editable = computed(() => props.canManage && !!capabilities.value?.can_edit && !stale.value)
// S potvrzeným právním profilem DPPO převezme postavení i podklad server (J6LegalProfileMatch).
const profileLocked = computed(() => !!legalProfile.value?.current)
const legalState = computed(() => legalProfile.value?.state ?? null)
const methodValid = computed(() => !manualMethod.value || (methodBasis.value.trim().length > 0 && methodEvidence.value.trim().length > 0))
const profileValid = computed(() => (legalKnown.value || !props.canManage) && methodValid.value
  && (profileLocked.value || (!!profileKind.value && profileEvidence.value.trim().length > 0)))
// Tlačítko zůstane vidět i tehdy, když připnutí server zrovna nepustí (např. nevyřízené návrhy); důvod ukáže pod ním.
// Je-li na místě obnova konceptu, připnutí se nenabízí: obnova převezme aktuální revizi profilu sama.
const canPinLegalProfile = computed(() => !!draft.value && editable.value && !!legalProfile.value?.pinnable && !restoreRecommended.value)
// Dostupnost akce podle serveru (J6DraftAvailability); starší odpověď bez příznaků akci nezakáže.
function serverAction(action: J6DraftAction) {
  return draft.value ? capabilities.value?.actions?.[action] : noDraftActions.value?.[action]
}
function serverAllows(action: J6DraftAction): boolean {
  return serverAction(action)?.allowed !== false
}
/** Důvod, proč server akci nepustí (přeložený kód, jinak zpráva serveru); jen když ji zakazuje server. */
function serverReason(action: J6DraftAction): string | undefined {
  if ((action === 'preview' || action === 'confirm') && sourceStale.value) return t('nonprofitTaxJ6.errors.nonprofit_tax_draft_source_stale')
  const flag = serverAction(action)
  if (!flag || flag.allowed || !flag.code) return undefined
  return te('nonprofitTaxJ6.errors.' + flag.code) ? t('nonprofitTaxJ6.errors.' + flag.code) : (flag.message ?? undefined)
}
const sourceStale = computed(() => capabilities.value?.source_stale === true)
const pendingProposals = computed(() => capabilities.value?.pending_proposals ?? 0)
// Obnova je na místě při konfliktu postavení, změněných podkladech nebo podkladech podle dřívějších pravidel; jinak zůstává v nabídce „…“.
// Tlačítko je jen v liště akcí, varování u podkladů a profilu jsou text.
const restoreRecommended = computed(() => legalState.value === 'conflict' || sourceStale.value || rulesChanged.value)
/** Obnova je hlavní krok plochy; ne u zastaralé plochy (nejdřív načíst přehled) ani když ji teď nejde provést (nevyřízené návrhy, nedoplněné postavení). */
const restorePrimary = computed(() => restoreRecommended.value && !changedElsewhere.value && !revisionHolds.value && restoreReady.value && profileValid.value)
const restoreReady = computed(() => !!draft.value && editable.value && !legalUnavailable.value && resetFixesConflict.value && serverAllows('restore'))
const canRestore = computed(() => restoreReady.value && !busy.value)
// Konflikt s modulem SVJ bez potvrzeného profilu: reset převezme jen postavení vybrané ve formuláři.
const svjModuleConflict = computed(() => legalState.value === 'conflict' && !legalProfile.value?.current)
const svjPostureChosen = computed(() => manualMethod.value ? profileKind.value === 'documented' && entityKind.value === 'svj' : profileKind.value === 'svj')
const resetFixesConflict = computed(() => !svjModuleConflict.value || svjPostureChosen.value)
// Bez konceptu a profilu se zapnutým modulem SVJ server založení s jiným postavením odmítne (J6LegalProfileMatch::adopt).
const openNeedsSvj = computed(() => !draft.value && !legalProfile.value?.current && legalProfile.value?.svj_module === true && !svjPostureChosen.value)
// Proč nejde otevřít obnovu: důvod serveru, jinak postavení ve formuláři, které konflikt s modulem SVJ neodstraní.
const restoreReason = computed(() => serverReason('restore')
  ?? (draft.value && editable.value && !resetFixesConflict.value ? t('nonprofitTaxJ6.restore.needsSvj') : undefined)
  ?? (draft.value && editable.value && !profileValid.value ? t('nonprofitTaxJ6.restore.needsPosture') : undefined))
// Profil, který nejde ověřit: server odmítne založení, reset, náhled i potvrzení (J6NonprofitTaxAction::legalState).
const legalUnavailable = computed(() => legalState.value === 'unavailable' || !!legalProfile.value?.error)
const legalUnavailableReason = computed(() => {
  const failure = legalProfile.value?.error
  if (!failure) return ''
  return te('nonprofitTaxJ6.legalProfile.errors.' + failure.code) ? t('nonprofitTaxJ6.legalProfile.errors.' + failure.code) : failure.message
})
const entityKindLabel = computed(() => profileLocked.value && entityKind.value ? t('nonprofitTaxJ6.profiles.' + entityKind.value) : entityKind.value)
const draftPostureLabel = computed(() => {
  const profile = draft.value?.header.profile
  const kind = profile?.kind === 'documented' ? (profile.entity_kind ?? 'documented') : (profile?.kind ?? 'documented')
  return t('nonprofitTaxJ6.profiles.' + kind)
})
const lockedRevision = computed(() => legalProfile.value?.pinned?.revision_no ?? legalProfile.value?.current?.revision_no ?? 0)
const knownErrors = new Set([
  'nonprofit_tax_period_locked', 'nonprofit_tax_draft_changed', 'nonprofit_tax_draft_source_not_captured',
  'nonprofit_tax_assessment_changed', 'nonprofit_tax_idempotency_conflict', 'nonprofit_tax_cursor_stale',
  'nonprofit_tax_legacy_history_requires_migration', 'nonprofit_tax_sources_incomplete',
  'nonprofit_tax_reconciliation_failed', 'nonprofit_tax_review_required', 'nonprofit_tax_gift_election_locked',
  'nonprofit_tax_facts_incomplete', 'nonprofit_tax_framework_unsupported', 'nonprofit_tax_preview_not_found',
  'nonprofit_tax_draft_rules_changed', 'nonprofit_tax_preview_changed',
  'nonprofit_tax_legal_profile_conflict', 'nonprofit_tax_legal_profile_mismatch', 'nonprofit_tax_legal_profile_missing',
  'nonprofit_tax_draft_proposals_pending', 'nonprofit_tax_draft_source_stale', 'nonprofit_tax_restore_plan_changed',
  'nonprofit_tax_restore_preview_not_found', 'nonprofit_tax_draft_proposal_not_applicable', 'nonprofit_tax_draft_proposal_not_found',
  'nonprofit_tax_draft_proposal_conflict',
  'nonprofit_tax_period_records_changed', 'nonprofit_tax_period_records_check_expired',
  'nonprofit_tax_period_records_posture', 'nonprofit_tax_period_rows_invalid',
])
// Generace hlášky (každá nová hláška) a generace stavu obrazovky (přehled, akce); obě zneplatní čekající obnovu profilu.
let errorGeneration = 0
let screenGeneration = 0
const legalProfileErrors = new Set(['nonprofit_tax_legal_profile_conflict', 'nonprofit_tax_legal_profile_mismatch', 'nonprofit_tax_legal_profile_missing'])

function codeOf(value: unknown): string | null {
  if (!value || typeof value !== 'object') return null
  const response = (value as { response?: { data?: unknown } }).response
  const data = response?.data
  if (!data || typeof data !== 'object') return null
  const errorValue = (data as { error?: unknown }).error
  if (typeof errorValue === 'string') return errorValue
  if (errorValue && typeof errorValue === 'object' && typeof (errorValue as { code?: unknown }).code === 'string') {
    return (errorValue as { code: string }).code
  }
  return typeof (data as { code?: unknown }).code === 'string' ? (data as { code: string }).code : null
}
/** Cesta pole a řádek podkladu z těla chyby pravidel (`error.field`, `error.source_id`), jinak null. */
function fieldOf(value: unknown): { field: string; source_id: string | null } | null {
  const errorValue = (value as { response?: { data?: { error?: unknown } } } | null)?.response?.data?.error
  if (!errorValue || typeof errorValue !== 'object') return null
  const { field, source_id: sourceId } = errorValue as { field?: unknown; source_id?: unknown }
  return typeof field === 'string' && field !== '' ? { field, source_id: typeof sourceId === 'string' ? sourceId : null } : null
}
/** Alokace a řádek z chyby nonprofit_tax_joint_changed (`error.joint`), jinak null. */
function jointOf(value: unknown): J6JointChange | null {
  const errorValue = (value as { response?: { data?: { error?: unknown } } } | null)?.response?.data?.error
  const joint = errorValue && typeof errorValue === 'object' ? (errorValue as { joint?: unknown }).joint : null
  return joint && typeof joint === 'object' && typeof (joint as { batch_id?: unknown }).batch_id === 'number'
    && typeof (joint as { expected?: unknown }).expected === 'object' ? joint as J6JointChange : null
}
/** Řádek podkladu, kterého se chyba týká (`error.source_id` u chyby řádku), jinak null. */
function sourceIdOf(value: unknown): string | null {
  const errorValue = (value as { response?: { data?: { error?: unknown } } } | null)?.response?.data?.error
  const id = errorValue && typeof errorValue === 'object' ? (errorValue as { source_id?: unknown }).source_id : null
  return typeof id === 'string' && id !== '' ? id : null
}
/**
 * Krytí nákladu: doklad nákladu a řádků jeho dobropisu nebo storna, které ve fondu nákladů chybí (`error.missing_source_ids`,
 * doklady v `error.lines`), jinak prázdný text.
 */
function fundingRowsOf(value: unknown): string {
  const id = sourceIdOf(value)
  if (id === null) return ''
  const data = (value as { response: { data: { error: { missing_source_ids?: unknown; missing_count?: unknown; lines?: Record<string, J6LineContext> | [] } } } }).response.data.error
  const lines = contextMap(data.lines)
  const label = (row: string) => lines[row] ? errorLineLabel(lines[row]) : journalLineLabel(t, locale.value, row, null)
  const missing = Array.isArray(data.missing_source_ids) ? data.missing_source_ids.filter((row): row is string => typeof row === 'string') : []
  return ' ' + t('nonprofitTaxJ6.fundedCostRow', { row: label(id) })
    + (missing.length ? ' ' + t('nonprofitTaxJ6.missingCorrectionRows', { rows: missing.map(label).join('; ') }) : '')
    + (typeof data.missing_count === 'number' && data.missing_count > missing.length ? ' ' + t('nonprofitTaxJ6.missingCorrectionMore', { count: data.missing_count - missing.length }) : '')
}
type ErrorRow = { label: string; entry: number }
/** Doklad, popis zápisu a text řádku bez opakování; účet, strana a částka odliší řádky jednoho zápisu. */
function errorLineLabel(line: J6LineContext): string {
  const words = (text: string | null | undefined) => (text ?? '').replace(/[^\p{L}\p{N}/_-]+/gu, ' ').trim()
  const [number, description, text] = [words(line.document_no), words(line.description), words(line.line_text)]
  const starts = (other: string, start: string) => (other + ' ').startsWith(start + ' ')
  // Krátké číslo dokladu („1“) se uvnitř textu najde i náhodou, proto se tam hledá až delší.
  const repeated = [description, text].some(other => starts(other, number) || (number.length > 3 && (' ' + other + ' ').includes(' ' + number + ' ')))
  return [repeated ? null : line.document_no, starts(text, description) ? null : line.description, text ? line.line_text : null,
    line.account_code && line.side ? line.account_code + ' ' + t('nonprofitTaxJ6.jointChange.sides.' + line.side) : line.account_code,
    line.amount_cents === undefined ? null : money(line.amount_cents), dateLabel(locale.value, line.date)].filter(Boolean).join(' · ')
}
/**
 * Řádek chyby (`error.source_id`) podle dokladu z odpovědi serveru (`error.lines`), bez ní z načtených podkladů. Řádek, který
 * server v deníku nenašel, je zaniklý; číslo řádku by uživateli nic neřeklo.
 */
function errorRowOf(value: unknown): { row: ErrorRow | null; text: string } {
  const id = sourceIdOf(value)
  if (id === null) return { row: null, text: '' }
  const data = (value as { response: { data: { error: { field?: unknown; funding_source_id?: unknown; deductible_min_cents?: number; deductible_max_cents?: number; pool_anchors?: unknown; lines?: Record<string, J6LineContext> | [] } } } }).response.data.error
  const lines = contextMap(data.lines), line = lines[id]
  const view = data.lines ? null : sourceView(id)
  const row = line ? { label: errorLineLabel(line), entry: line.entry_id } : view ? { label: viewLabel(view), entry: view.row.entry_id } : null
  const pools = (Array.isArray(data.pool_anchors) ? data.pool_anchors : []).flatMap(anchor => typeof anchor === 'string' && lines[anchor] ? [errorLineLabel(lines[anchor])] : [])
  const funding = typeof data.funding_source_id === 'string' ? lines[data.funding_source_id] : undefined
  return { row, text: (row ? ' ' + t('nonprofitTaxJ6.errorRow', { row: row.label }) : data.lines ? ' ' + t('nonprofitTaxJ6.errorRowGone') : '')
    + (pools.length ? ' ' + t('nonprofitTaxJ6.errorPools', { rows: pools.join('; ') }) : '')
    + (funding && data.field === 'deductible_funded_cents' ? ' ' + t('nonprofitTaxJ6.errorLinkDeductible', { source: errorLineLabel(funding), min: money(data.deductible_min_cents ?? 0), max: money(data.deductible_max_cents ?? 0) }) : '')
    + (funding && data.field === 'amount_cents' ? ' ' + t('nonprofitTaxJ6.errorLinkAmount', { source: errorLineLabel(funding) }) : '') }
}
function report(value: unknown) {
  const code = codeOf(value)
  errorField.value = fieldOf(value)
  undeclaredActivity.value = false
  errorCode.value = code
  // Jen nová zpráva: co už přehled o konceptu hlásil, o potvrzené revizi nic nedokládá.
  if (code && (code === 'nonprofit_tax_assessment_changed' || (code === 'nonprofit_tax_draft_source_stale' && !sourceStale.value)
    || (code === 'nonprofit_tax_draft_rules_changed' && !rulesChanged.value) || legalProfileErrors.has(code))) refusedSinceOverview.value = true
  jointChange.value = code === 'nonprofit_tax_joint_changed' ? jointOf(value) : null
  // Koncept smazaný v jiné záložce (draft_not_found) je zastaralá plocha stejně jako změněný koncept: úpravy se zamknou.
  if (code === 'nonprofit_tax_cursor_stale' || code === 'nonprofit_tax_draft_changed' || code === 'nonprofit_tax_assessment_changed'
    || code === 'nonprofit_tax_draft_not_found') {
    stale.value = true
    invalidatePages()
  }
  if (code === 'nonprofit_tax_draft_rules_changed' && envelope.value) {
    // Fond zaúčtovaný po načtení konceptu: místo náhledu se nabídne obnova konceptu.
    envelope.value = { ...envelope.value, capabilities: { ...envelope.value.capabilities, can_preview: false, can_confirm: false,
      reason_code: 'nonprofit_tax_draft_rules_changed' } }
  }
  // Server zjistil změněné podklady (náhled, potvrzení): ukázat pruh s obnovou konceptu.
  if (code === 'nonprofit_tax_draft_source_stale' && envelope.value) {
    envelope.value = { ...envelope.value, capabilities: { ...envelope.value.capabilities, source_stale: true } }
  }
  if (code === 'nonprofit_tax_preview_not_found' || code === 'nonprofit_tax_preview_changed' || code === 'nonprofit_tax_period_funding_unused') dropPreview()
  // Chyba z klienta API bez odpovědi serveru nese klíč překladu (např. strop stránky): ukázat text, ne klíč.
  const local = !code && value instanceof Error && value.message.startsWith('nonprofitTaxJ6.') && te(value.message) ? t(value.message) : undefined
  const translated = local ?? (code && knownErrors.has(code) ? t('nonprofitTaxJ6.errors.' + code) : undefined)
  // Hláška zámku daru může vypsat období, která je nutné nejdřív odvolat; bez ní by uživatel nevěděl, jak dál.
  // Hlášku bez seznamu období nahradí překlad.
  const listsPeriods = code === 'nonprofit_tax_gift_election_locked' && /\d{4}-\d{2}-\d{2}/.test(apiErrorMessage(value, ''))
  // Chyba řádku (`error.source_id`) z náhledu nebo potvrzení: k hlášce serveru připojit, kterého řádku podkladu se týká.
  const namesRow = code === 'nonprofit_tax_facts_incomplete' || code === 'nonprofit_tax_review_required' || listsPeriods
  const named = namesRow ? errorRowOf(value) : null
  errorEntry.value = named?.row?.entry ?? null
  // Nesouhlas se společnou alokací: náprava v jazyce uživatele, alokaci a řádek s odkazy ukáže J6JointChangeNotice.
  const joint = jointChange.value
  const message = joint
    ? t('nonprofitTaxJ6.jointChange.' + (joint.remedy === 'rebook' ? 'rebookIntro' : joint.reason === 'missing' ? 'missingIntro' : 'changedIntro'))
    : namesRow
      ? apiErrorMessage(value, translated) + named!.text + overlapText(value)
      : (translated ?? apiErrorMessage(value))
        + (code === 'nonprofit_tax_funding_native_credit_note' || code === 'nonprofit_funding_cost_overcovered' ? fundingRowsOf(value) : '')
  // Nová hláška nahrazuje výsledky dřívějších obnov stavu profilu.
  const generation = ++errorGeneration
  // Profil se mezitím změnil (potvrzení v jiném okně): obnovit stav profilu a pole postavení.
  if (code && legalProfileErrors.has(code)) {
    const conflict = code === 'nonprofit_tax_legal_profile_conflict'
    // Konflikt vysvětlí box stavu profilu; chybový pruh jen tehdy, když se stav nepodaří obnovit.
    error.value = conflict ? '' : message
    void refreshLegalProfile().then((refreshed) => {
      // Mezitím přišla jiná hláška, přehled nebo akce: výsledek už nepatří k tomuto stavu obrazovky.
      if (generation !== errorGeneration || refreshed === 'discarded') return
      // U zastaralého konceptu radí pruh „obnovte přehled“; rada k resetu nebo opakování by mu odporovala.
      if (refreshed === 'stale') error.value = ''
      // Bez obnoveného stavu neplatí „formulář jsme obnovili“: rada obnovit přehled.
      else if (refreshed === 'failed') error.value = code === 'nonprofit_tax_legal_profile_mismatch' ? t('nonprofitTaxJ6.legalProfile.refreshFailed') : message
      else if (conflict && legalState.value !== 'conflict') error.value = message
    })
    return
  }
  error.value = message
  void checkActivityError(generation)
}
/**
 * Chyba druhu činnosti řádku: chybí mu doložení (záložka Činnosti), nebo druh sám (členění v dokladu)? Server obojí hlásí stejným
 * kódem i polem, rozhodne řádek podkladu. Filtr prochází snímek po částech, stránka tedy může být prázdná a mít pokračování.
 */
async function checkActivityError(generation: number) {
  const target = errorField.value
  const id = draft.value?.id
  if (target?.field !== ACTIVITY_KIND_FIELD || !target.source_id || !id) return
  try {
    let cursor: string | null = null
    do {
      const page: J6DraftSourcePage = await nonprofitTaxJ6Api.draftSource(props.supplierId, props.periodId, id, cursor, PAGE_LIMIT, { source_id: target.source_id })
      if (generation !== errorGeneration) return
      const row = page.rows.find(item => item.id === target.source_id)
      if (row) { undeclaredActivity.value = row.activity_kind_id !== null; return }
      cursor = page.after
    } while (cursor)
  } catch { /* Hláška řádek pojmenovává i bez odkazu. */ }
}
/** Smaže hlášku na začátku akce nebo přehledu a zneplatní čekající obnovu stavu profilu. */
function clearError() {
  errorGeneration++
  screenGeneration++
  error.value = ''
  errorField.value = null
  errorCode.value = null
  jointChange.value = null
  errorEntry.value = null
}
function requestBody(): J6DraftOpenRequest {
  let body: J6DraftOpenRequest = {}
  if (!profileLocked.value) {
    if (!profileKind.value) throw new Error('nonprofitTaxJ6.profileRequired')
    const profile: NonNullable<J6DraftOpenRequest['profile']> = { kind: profileKind.value, evidence: profileEvidence.value.trim() }
    if (profileKind.value === 'documented' && entityKind.value.trim()) profile.entity_kind = entityKind.value.trim()
    body = { profile }
  }
  if (!manualMethod.value) return body
  const period = current.value?.header.period
  if (!period) throw new Error('nonprofitTaxJ6.periodRequired')
  return { ...body, method: { mode: 'documented_manual', valid_from: period.starts_on, valid_to: period.ends_on,
    legal_basis: methodBasis.value.trim(), evidence: methodEvidence.value.trim() } }
}
/**
 * Pole postavení. Se zamčeným profilem postavení, které převezme založení nebo reset konceptu
 * (postavení konceptu v konfliktu ukazuje box stavu profilu); doložení je z konceptu, v konfliktu
 * a bez konceptu prázdné (převezme se z profilu). Bez profilu podle konceptu; bez profilu
 * i konceptu zůstává rozepsaný ruční výběr.
 */
function syncProfileFields() {
  const header = draft.value?.header
  const legal = legalProfile.value?.current
  if (legal) {
    profileKind.value = manualMethod.value ? 'documented' : legal.kind
    entityKind.value = manualMethod.value ? legal.kind : ''
    profileEvidence.value = header && legalState.value !== 'conflict' ? header.profile.evidence : ''
    return
  }
  if (!header) {
    // Bez konceptu a profilu se zapnutým modulem SVJ předvyplní postavení SVJ (jiné server při založení odmítne).
    if (legalProfile.value?.svj_module && !profileKind.value) {
      profileKind.value = manualMethod.value ? 'documented' : 'svj'
      if (manualMethod.value && !entityKind.value) entityKind.value = 'svj'
    }
    return
  }
  profileKind.value = header.profile.kind
  profileEvidence.value = header.profile.evidence
  entityKind.value = header.profile.entity_kind ?? ''
  // Modul SVJ bez profilu: ruční koncept bez doloženého druhu organizace si ho obnovou doplní (jako server).
  if (svjModuleConflict.value && manualMethod.value && !entityKind.value.trim()) {
    profileKind.value = 'documented'
    entityKind.value = 'svj'
  }
}
/**
 * Obnoví stav profilu po chybě akce. 'discarded' = během požadavku se změnila firma, období,
 * místní koncept nebo proběhl přehled či akce (výsledek patří jinému stavu); novější hlášku
 * chrání generace hlášek v report();
 * 'stale' = koncept na serveru změnila jiná operace.
 */
async function refreshLegalProfile(): Promise<'ok' | 'failed' | 'discarded' | 'stale'> {
  if (!props.canManage) return 'failed'
  const supplier = props.supplierId
  const period = props.periodId
  const draftKey = () => envelope.value ? envelope.value.draft.id + ':' + envelope.value.draft.revision_no : null
  const startedFor = draftKey()
  const startedGeneration = screenGeneration
  const changed = () => supplier !== props.supplierId || period !== props.periodId || draftKey() !== startedFor
    || screenGeneration !== startedGeneration
  try {
    // Otisk podkladů z přehledu: server pak podklady kvůli příznaku zastarání neprochází znovu.
    const mine = await nonprofitTaxJ6Api.currentDraft(supplier, period, current.value?.input_hash)
    if (changed()) return 'discarded'
    // Stav profilu by patřil jiné hlavičce, než jakou obrazovka ukazuje.
    if (startedFor !== null && (mine.draft ? mine.draft.id + ':' + mine.draft.revision_no : null) !== startedFor) {
      stale.value = true
      return 'stale'
    }
    legalProfile.value = mine.legal_profile
    legalKnown.value = true
    if (envelope.value) envelope.value = { ...envelope.value, legal_profile: mine.legal_profile }
    if (!draft.value || profileLocked.value) syncProfileFields()
    return 'ok'
  } catch {
    // Chybu akce hlásí report(); obnova stavu profilu je jen doplněk.
    return changed() ? 'discarded' : 'failed'
  }
}
/** `keepSource`: tabulku podkladů neremountovat (po uložení rozhodnutí si stránku znovu načte sama týmž kurzorem). */
function invalidatePages(keepSource = false) {
  if (!keepSource) {
    sourceKey.value++
    sourceViewList.value = []
  }
  decisions.value = []
  collectionAfter.value = null
  collectionCursor.value = null
  collectionBack.value = []
  collectionRequest++
  collectionState.value = 'none'
  dropPreview()
}
function dropPreview() {
  previewPageRequest++
  confirmRetry.value = null
  preview.value = null
  previewPage.value = null
  previewPageNo.value = 0
  acknowledged.value = false
  unusedAccepted.value = false
}
function adopt(next: J6DraftEnvelope, keepSource = false) {
  // Odpověď úpravy nezjišťuje zastarání podkladů ani změnu pravidel; u téhož snímku platí dříve zjištěný stav.
  envelope.value = mergeJ6Envelope(envelope.value, next)
  legalProfile.value = next.legal_profile
  legalKnown.value = true
  stale.value = false
  invalidatePages(keepSource)
}
/** Hláška bez chyby serveru (kurzor historie, koncept změněný jinde): nahradí i pole a upozornění dřívější chyby. */
function notice(message: string) {
  errorGeneration++
  error.value = message
  errorField.value = null
  errorCode.value = null
  jointChange.value = null
  errorEntry.value = null
}
function idempotencyKey() {
  if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID()
  return 'j6-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2)
}

/** Koncept načtený ze serveru: obálka i formulář postavení a metody. */
function adoptLoaded(mine: J6CurrentDraft) {
  if (!mine.draft || !mine.capabilities) return
  // Schéma rozhodnutí patří k obálce: bez něj by editor rozhodnutí u navázaného konceptu nenabídl tituly.
  adopt({ draft: mine.draft, capabilities: mine.capabilities, legal_profile: mine.legal_profile, decision_schema: mine.decision_schema ?? null })
  // Metodu nastavit před poli postavení: zamčený výběr z ní odvozuje cíl resetu.
  manualMethod.value = !!mine.draft.header.method
  methodBasis.value = mine.draft.header.method?.legal_basis ?? ''
  methodEvidence.value = mine.draft.header.method?.evidence ?? ''
  syncProfileFields()
}
/**
 * Hromadné doplnění změnilo podklady: převezme se hlavička ze souhrnu zjištění a koncept se načte s novým otiskem, takže server
 * podklady znovu neprochází. Rozepsaný formulář, záložka i panel s výsledkem doplnění zůstanou.
 */
async function sourcesClassified(source: J6CurrentSourceHeader) {
  // Rozběhnutý přehled mohl podklady projít ještě před doplněním a novější hlavičku by přepsal: načíst ho znovu.
  if (loading.value) return requestOverview()
  current.value = source
  await refreshDraft(source)
}
/**
 * Podklady, proti kterým koncept ještě není ověřený: ověření se zopakuje po konci zápisu nebo jiné akce plochy. Neúspěch (`failed`)
 * ukazuje vlastní pruh, dokud se ověření nepovede; společnou chybu plochy by smazala nebo překryla kterákoli další akce.
 */
const unverified = shallowRef<{ source: J6CurrentSourceHeader; failed: boolean } | null>(null)
async function refreshDraft(source: J6CurrentSourceHeader, retry = true): Promise<void> {
  if (!props.canManage) return
  // Zápis skupiny pokračuje na své revizi; přehled se načte po jeho konci.
  if (groupRunning.value) { overviewPending = true; return }
  const supplier = props.supplierId
  const period = props.periodId
  const draftKey = () => draft.value ? draft.value.id + ':' + draft.value.revision_no : null
  const startedFor = draftKey()
  // Jiná firma nebo období, novější hlavička nebo nové načtení přehledu: výsledek patří jinému stavu obrazovky.
  const superseded = () => supplier !== props.supplierId || period !== props.periodId || current.value?.input_hash !== source.input_hash || loading.value
  try {
    const mine = await nonprofitTaxJ6Api.currentDraft(supplier, period, source.input_hash)
    if (superseded()) return
    if (groupRunning.value) { overviewPending = true; return }
    // Koncept mezitím změnila akce na ploše: odpověď může nést starší revizi.
    if (draftKey() !== startedFor) {
      if (retry) return refreshDraft(source, false)
      unverified.value = { source, failed: false }
      return requestOverview()
    }
    // Koncept založený, změněný nebo smazaný v jiném okně: tiché převzetí by pustilo otevřený editor přepsat cizí rozhodnutí a smazalo
    // rozepsaný formulář. Plocha je zastaralá stejně jako po odmítnutém zápisu (409) a nabídne nové načtení.
    if (startedFor !== (mine.draft ? mine.draft.id + ':' + mine.draft.revision_no : null)) {
      // Novější revize může být vlastní zápis, jehož odpověď ještě nedorazila: ověřit znovu po jeho konci.
      if (busy.value) { unverified.value = { source, failed: false }; return }
      unverified.value = null
      stale.value = true
      invalidatePages()
      // Otevřený editor rozhodnutí se zamkne a překrývá varování stránky: důvod ukáže i on.
      notice(t('nonprofitTaxJ6.errors.nonprofit_tax_draft_changed'))
      return
    }
    unverified.value = null
    legalProfile.value = mine.legal_profile
    legalKnown.value = true
    noDraftActions.value = mine.actions ?? null
    if (!mine.draft || !mine.capabilities) syncProfileFields()
    else {
      envelope.value = { draft: mine.draft, capabilities: mine.capabilities, legal_profile: mine.legal_profile, decision_schema: mine.decision_schema ?? null }
      if (profileLocked.value) syncProfileFields()
      // Náhled nad podklady před doplněním by server k potvrzení nepustil.
      if (sourceStale.value) dropPreview()
    }
  } catch {
    if (superseded()) return
    // Platnost náhledu nad novými podklady není ověřená.
    dropPreview()
    unverified.value = { source, failed: true }
  }
}

/** Ověření tlačítkem: jedno volání, dokud server neodpoví. */
const verifying = ref(false)
async function verifyDraft() {
  if (!unverified.value || verifying.value) return
  verifying.value = true
  try { await refreshDraft(unverified.value.source) }
  finally { verifying.value = false }
}

let loadedContext = ''
let overviewRun = 0
/** Poslední načtení přehledu selhalo: hodnoty z předchozího už nemusí platit. */
const overviewFailed = ref(false)
/** Číslo posledního načtení přehledu pro box. */
const overviewRuns = ref(0)
async function loadOverview() {
  const supplier = props.supplierId
  const period = props.periodId
  const run = ++overviewRun
  const outdated = () => run !== overviewRun || supplier !== props.supplierId || period !== props.periodId
  // Jiná firma nebo období: rozepsané postavení (třeba převzaté z profilu předchozího období) nepatří sem.
  // Návrat do téže záložky (KeepAlive) rozepsaný ruční výběr zachová.
  if (loadedContext !== supplier + ':' + period) {
    loadedContext = supplier + ':' + period
    profileKind.value = ''
    profileEvidence.value = ''
    entityKind.value = ''
    manualMethod.value = false
    methodBasis.value = ''
    methodEvidence.value = ''
  }
  loading.value = true
  overviewRuns.value = run
  groups.clear()
  overviewFailed.value = false
  // Nový přehled koncept ověří sám.
  unverified.value = null
  overviewHeld.value = false
  clearError()
  stale.value = false
  changedElsewhere.value = false
  envelope.value = null
  editorTarget.value = null
  invalidatePages()
  historyKey.value++
  legalProfile.value = null
  legalKnown.value = false
  restoreOpen.value = false
  noDraftActions.value = null
  try {
    // Přehled období projde podklady a spočítá jejich otisk; koncept z něj odvodí zastarání bez druhého průchodu.
    const summary = await nonprofitTaxJ6Api.periodSummary(supplier, period)
    if (outdated()) return
    const [firstHistory, mine] = await Promise.all([
      nonprofitTaxJ6Api.history(supplier, period, null, PAGE_LIMIT),
      props.canManage ? nonprofitTaxJ6Api.currentDraft(supplier, period, summary.source.input_hash) : Promise.resolve(null),
    ])
    if (outdated()) return
    current.value = summary.source
    latest.value = summary.latest
    history.value = firstHistory
    legalProfile.value = mine?.legal_profile ?? null
    refusedSinceOverview.value = false
    legalKnown.value = !!mine
    noDraftActions.value = mine?.actions ?? null
    if (mine?.draft && mine.capabilities) {
      adoptLoaded(mine)
      reloadDecisions()
    } else syncProfileFields()
  } catch (value) {
    if (run === overviewRun) {
      overviewFailed.value = true
      report(value)
    }
  } finally { if (run === overviewRun) loading.value = false }
}
const headConfirmedId = computed(() => history.value.head.status === 'confirmed' ? history.value.head.assessment_id : null)
async function openDraft() {
  if (!profileValid.value || busy.value) return
  working.value = true
  clearError()
  const scope = actionScope()
  try {
    const next = await nonprofitTaxJ6Api.openDraft(props.supplierId, props.periodId, requestBody())
    if (scope.late()) return
    adopt(next)
    syncProfileFields()
    active.value = 'source'
  } catch (value) { if (scope.foreign()) reportLate(value, scope.from); else report(value) }
  finally { working.value = false }
}
/** Potvrzení „Začít znovu“ dialogem aplikace; reset zahodí rozpracovaná data konceptu. */
const resetAsk = ref(false)
function askReset() {
  if (!draft.value || busy.value || !profileValid.value || !resetFixesConflict.value || legalUnavailable.value) return
  resetAsk.value = true
}
async function resetDraft() {
  if (!draft.value || busy.value || !profileValid.value || !resetFixesConflict.value || legalUnavailable.value) {
    resetAsk.value = false
    return
  }
  working.value = true
  clearError()
  const scope = actionScope()
  try {
    const next = await nonprofitTaxJ6Api.resetDraft(props.supplierId, props.periodId, draft.value.id, {
      expected_revision: draft.value.revision_no,
      ...requestBody(),
    })
    if (scope.late()) return
    adopt(next)
    syncProfileFields()
    reloadDecisions()
  } catch (value) { if (scope.foreign()) reportLate(value, scope.from); else report(value) }
  finally {
    working.value = false
    resetAsk.value = false
  }
}
/** Obnovený koncept nebo vyřízené návrhy přenosu: nový stav konceptu a jeho podklady. */
async function adoptChanged(next: J6DraftEnvelope) {
  clearError()
  // Panel obnovy i seznam návrhů se tím odpojí dřív, než by ohlásily konec požadavku.
  restoreBusy.value = false
  proposalsBusy.value = false
  restoreOpen.value = false
  adopt(next)
  syncProfileFields()
  reloadDecisions()
}
/** Tělo obnovy: postavení z formuláře jen bez potvrzeného profilu, metoda z formuláře. */
function restoreBody(): J6DraftOpenRequest {
  return requestBody()
}
/** Připne aktuální revizi právního profilu se stejným postavením; rozhodnutí konceptu zůstanou. */
async function pinLegalProfile() {
  if (!draft.value || !canPinLegalProfile.value || busy.value) return
  working.value = true
  clearError()
  const scope = actionScope()
  try {
    const next = await nonprofitTaxJ6Api.pinLegalProfile(props.supplierId, props.periodId, draft.value.id, {
      expected_revision: draft.value.revision_no,
    })
    if (scope.late()) return
    adopt(next)
    syncProfileFields()
    reloadDecisions()
  } catch (value) { if (scope.foreign()) reportLate(value, scope.from); else report(value) }
  finally { working.value = false }
}
function sourceLoaded(views: J6SourceView[]) {
  sourceViewList.value = views
  rowsRevision.value = draftRevision()
}
/**
 * Návrh titulu podle účtu ustupuje rozhodnutím uloženým k období, jejich změnu ale revize konceptu nehlídá. Po náhledu a zrušení
 * se proto návrhy u této revize přestanou nabízet; vrátí se s další revizí, ke které se podklady i skupiny načtou znovu.
 */
const suggestionsOff = ref<string | null>(null)
/** Revize, při které přišla zobrazená stránka řádků: po uložení rozhodnutí na ploše do nového načtení zůstává dřívější. */
const rowsRevision = ref<string | null>(null)
const draftRevision = () => draft.value ? draft.value.id + ':' + draft.value.revision_no : null
const noSuggestions = computed(() => suggestionsOff.value === draftRevision())
function stopSuggestions() {
  suggestionsOff.value = draftRevision()
}
function sourceView(id: string): J6SourceView | null {
  return editorTarget.value?.view?.row.id === id ? editorTarget.value.view : sourceViewList.value.find(candidate => candidate.row.id === id) ?? null
}
function viewLabel(view: J6SourceView): string {
  return [view.entry?.document_no || view.row.account_code, view.entry?.description, dateLabel(locale.value, view.row.date)].filter(Boolean).join(' · ')
}
/** Popis řádku podkladu pro rozhodnutí: doklad a popis, bez načteného kontextu jen číslo řádku deníku. */
function sourceLabel(id: string): string {
  const view = sourceView(id)
  if (view) return viewLabel(view)
  return journalLineLabel(t, locale.value, id, decisionLines.value[id])
}
/** Změna konceptu z panelu činností nebo financování: panel zůstane, jen znovu načte svůj seznam. */
function adoptPanel(next: J6DraftEnvelope) {
  clearError()
  adopt(next)
}

/** Zapsané dávky skupiny nebo koncept obnovený po souběžné změně: převzít obálku, souhrn skupin se načte znovu. */
function adoptGroups(next: J6DraftEnvelope) {
  clearError()
  adopt(next)
}
function groupRunningChanged(value: boolean) {
  groupRunning.value = value
  if (!value) void nextTick(overviewAfterGroup)
}
function groupOpenChanged(value: boolean) {
  groupOpen.value = value
  if (!value) void nextTick(overviewAfterGroup)
}
/** „Zobrazit řádky“ skupiny: tabulka podkladu s filtrem skupiny (filtr tabulky žije v URL). */
async function showGroupRows(filter: J6SourceFilter) {
  // Odpojení souhrnu skupin by uprostřed zápisu ukončilo smyčku dávek.
  if (groupRunning.value) return
  await router.replace({ query: sourceFilterToQuery(route.query, filter) }).catch(() => {})
  sourceMode.value = 'rows'
}

async function selectTab(tab: Tab) {
  // Záložka podkladů drží panel skupiny: přepnutím během zápisu by se smyčka zápisu přerušila uprostřed.
  // Panel činností a financování by odpojený nepředal výsledek svého zápisu.
  if ((groupRunning.value || childWriting.value) && tab !== active.value) return
  active.value = tab
  collectionCursor.value = null
  collectionBack.value = []
  if (!draft.value || tab !== 'decisions') return
  await loadCollection(tab, null)
}
/** Převzatý koncept vyprázdnil seznam otevřené záložky Rozhodnutí; čekající přehled ho načte sám. */
function reloadDecisions() {
  if (active.value === 'decisions' && !overviewPending) void loadCollection('decisions', null)
}
async function loadCollection(tab: Tab, cursor: string | null) {
  if (!draft.value) return
  const scope = actionScope()
  const request = ++collectionRequest
  const outdated = () => request !== collectionRequest || scope.reloaded()
  collectionState.value = 'loading'
  try {
    if (tab === 'decisions') {
      const page = await nonprofitTaxJ6Api.decisions(props.supplierId, props.periodId, draft.value.id, cursor, PAGE_LIMIT)
      if (outdated()) return
      decisions.value = page.rows; collectionAfter.value = page.after
      decisionLines.value = contextMap(page.lines)
    }
    collectionCursor.value = cursor
    collectionState.value = 'loaded'
  } catch (value) {
    if (outdated()) return
    collectionState.value = 'failed'
    report(value)
  }
}
async function collectionNext() {
  if (!collectionAfter.value) return
  collectionBack.value.push(collectionCursor.value)
  await loadCollection(active.value, collectionAfter.value)
}
async function collectionPrevious() {
  const cursor = collectionBack.value.pop()
  if (cursor === undefined) return
  await loadCollection(active.value, cursor)
}
/** Úprava uloženého rozhodnutí: řádek z načtené stránky podkladů, jinak ho editor dočte sám. */
function editDecision(row: J6DecisionRow) {
  editorTarget.value = { source_id: row.source_id, payload: row.payload,
    view: sourceViewList.value.find(candidate => candidate.row.id === row.source_id) ?? null }
}
/** „Posoudit“ v podkladech otevře editor nad seznamem; řádek s rozhodnutím se otevře k úpravě, ne prázdný. */
function assessSource(view: J6SourceView) {
  const suggest = !noSuggestions.value && rowsRevision.value === draftRevision()
  editorTarget.value = { source_id: view.row.id, payload: view.decision ?? null, view: suggest ? view : { ...view, titleSuggested: undefined } }
}
const recordsPanel = ref<InstanceType<typeof J6PeriodRecordsPanel> | null>(null)
/** Změna uložených záznamů období z horního panelu: otevřená karta Financování si načte stav znovu. */
const periodToken = ref(0)
function periodStored() {
  periodToken.value++
  if (preview.value?.missing_funding?.count) unusedChanged()
}
/** Fond nebo vazbu u období změnila karta Financování. */
function fundingStored() {
  recordsPanel.value?.periodChanged()
  void proposalsPanel.value?.reload()
}
/** Uzavřené období: uložená rozhodnutí se jen zobrazí. */
const recordsLocked = computed(() => serverAction(draft.value ? 'group' : 'open')?.code === LOCKED)
/** Proč teď nejde uložit ani použít rozhodnutí období. */
const recordsReason = computed(() => groupOpen.value ? t('nonprofitTaxPeriodRecords.groupOpen')
  : outdatedView.value ? t('nonprofitTaxJ6.stale')
  // Změnu, na kterou narazil až zápis, nese jen příznak konceptu, ne oprávnění akcí.
  : sourceStale.value ? t('nonprofitTaxJ6.errors.nonprofit_tax_draft_source_stale')
  : rulesChanged.value ? t('nonprofitTaxJ6.errors.nonprofit_tax_draft_rules_changed') : serverReason('group'))
const recordsBlocked = computed(() => !editable.value || outdatedView.value || groupOpen.value || sourceStale.value || rulesChanged.value || !serverAllows('group'))
/** Panel po zápisu neví, zda plocha drží aktuální koncept: srovná ji jen Obnovit přehled. */
function recordsOutdated() {
  stale.value = true
  invalidatePages()
}
/** Řádek změněný od uložení: editor ho předvyplní uloženým; `decided` = v konceptu je ještě dřívější převzaté rozhodnutí. */
function assessSaved(target: { source_id: string; payload: J6TaxDecision; decided: boolean }) {
  editorTarget.value = { source_id: target.source_id, payload: target.payload, prefilled: !target.decided, view: sourceViewList.value.find(candidate => candidate.row.id === target.source_id) ?? null }
}
/** Uložené rozhodnutí: převzít koncept, zavřít editor a obnovit seznam, ze kterého se otevřel. */
async function decisionSaved(next: J6DraftEnvelope) {
  clearError()
  groups.decided(editorTarget.value?.payload && !editorTarget.value.prefilled ? 0 : 1, next.draft)
  // Podklady zůstanou na stejné stránce: řádky snímku se uložením nemění, tabulka znovu načte stránku týmž kurzorem.
  const table = active.value === 'source' ? sourceTable.value : null
  // Seznam rozhodnutí zůstane na stejné stránce i s historií listování: kurzor je keyset podle řádku podkladu
  // a server ho neváže na revizi konceptu, takže platí i po uložení.
  const cursor = collectionCursor.value
  const back = [...collectionBack.value]
  adopt(next, !!table)
  editorTarget.value = null
  toast.success(t('nonprofitTaxJ6.decisionSaved'))
  // Čeká nové načtení přehledu, třeba už jiného období: seznam načte ono.
  if (overviewPending) return
  if (active.value === 'decisions') {
    collectionBack.value = back
    await loadCollection('decisions', cursor)
  } else if (table) await table.reload()
}
const restorePanel = ref<InstanceType<typeof J6DraftRestorePanel> | null>(null)
/**
 * Zastaralá nabídka přijetí v editoru: editor zavřít (rozepsané rozhodnutí patří ke starým podkladům) a otevřít obnovu konceptu.
 * Panel obnovy je nad tabulkami, odkud se editor otevírá; posune se proto do zobrazení a převezme fokus, jinak by po zavření
 * editoru nebylo vidět, že se něco stalo.
 */
async function restoreFromEditor() {
  if (!canRestore.value || !profileValid.value) return
  editorTarget.value = null
  await openRestore()
}
/** Otevře panel obnovy konceptu, posune ho do zobrazení a předá mu fokus. */
async function openRestore() {
  if (!canRestore.value || !profileValid.value) return
  restoreOpen.value = true
  await nextTick()
  focusTarget(restorePanel.value?.$el as HTMLElement | undefined)
}
function focusTarget(el: HTMLElement | null | undefined) {
  el?.scrollIntoView?.({ block: 'start', behavior: 'smooth' })
  el?.focus({ preventScroll: true })
}
const findingsPanel = ref<InstanceType<typeof J6SourceFindings> | null>(null)
/** Řádky k doplnění a celkem ze stejné odpovědi panelu zjištění; do jejího načtení jen hlavička přehledu. */
// Přehled jiného období se teprve načítá: počty panelu nového období pod hlavičku starého nepatří.
const findingTotals = computed(() => current.value?.header.period.id === props.periodId ? findingsPanel.value?.totals ?? null : null)
const sourcesComplete = computed(() => findingTotals.value ? findingTotals.value.lines === 0 : current.value?.finding_count === 0)
const sourceRows = computed(() => findingTotals.value?.rows ?? current.value?.row_count ?? 0)
const sourcesText = computed(() => {
  const totals = findingTotals.value
  if (totals?.rows === 1) return t('nonprofitTaxJ6.sourcesOnlyRow')
  if (totals) return t('nonprofitTaxJ6.sourcesToComplete', { ...totals }, totals.lines)
  const { row_count: count = 0, finding_count: findings = 0 } = current.value ?? {}
  return t('nonprofitTaxJ6.sourcesNeedWork', { count, findings: t('nonprofitTaxJ6.findings', { count: findings }, findings) }, count)
})
/** Tlačítko po načtení řádků zmizí, proto fokus převezme panel zjištění. */
function showFindingRows() {
  const panel = findingsPanel.value
  if (!panel) return
  focusTarget(panel.$el as HTMLElement)
  void panel.showAll()
}
const mainTabList = ref<HTMLElement | null>(null)
/** Záložka Činnosti je pod hlavičkou a zjištěními: přepnout, posunout na ni stránku a předat jí fokus. */
function openActivities() {
  return openTab('activities')
}
const proposalsPanel = ref<InstanceType<typeof J6CarryProposals> | null>(null)
const profileSelect = ref<HTMLSelectElement | null>(null)
/**
 * Náprava blokace skupinového režimu (#566: chyba blokující výkaz nabízí nápravu). Cíle jsou nad záložkami plochy;
 * nabízí se jen ty, které jsou právě vidět a jdou použít.
 */
const groupResolvable = computed<J6GroupBlock[]>(() => {
  const blocks: J6GroupBlock[] = []
  if (props.canManage && draft.value) blocks.push('sourceStale', 'rulesChanged', 'sourceNotCaptured', 'profileConflict')
  if ((current.value?.finding_count ?? 0) > 0) blocks.push('sourceIncomplete')
  if (props.canManage && draft.value && pendingProposals.value > 0) blocks.push('proposals')
  if (!profileLocked.value && !(draft.value && !editable.value)) blocks.push('noSchema')
  return blocks
})
async function resolveGroupBlock(block: J6GroupBlock) {
  if (block === 'sourceStale' || block === 'rulesChanged' || block === 'sourceNotCaptured' || block === 'profileConflict') return openRestore()
  if (block === 'sourceIncomplete') {
    const findings = findingsPanel.value
    findings?.ensureRows()
    return focusTarget(findings?.$el as HTMLElement | undefined)
  }
  if (block === 'proposals') return focusTarget(proposalsPanel.value?.$el as HTMLElement | undefined)
  // Schéma rozhodnutí plyne z postavení v hlavičce konceptu: zvolené postavení převezme až obnova konceptu.
  if (block === 'noSchema') return canRestore.value && profileValid.value ? openRestore() : focusTarget(profileSelect.value)
}
/** @returns true, když změna proběhla */
async function mutate(run: () => Promise<J6DraftEnvelope>, reload: Tab, applied?: (next: J6DraftEnvelope) => void): Promise<boolean> {
  if (!draft.value || busy.value) return false
  working.value = true
  clearError()
  const scope = actionScope()
  try {
    const next = await run()
    if (scope.late()) return true
    applied?.(next)
    adopt(next)
    active.value = reload
    await loadCollection(reload, null)
    return true
  } catch (value) { if (scope.foreign()) reportLate(value, scope.from); else report(value); return false }
  finally { working.value = false }
}
function deleteDecision(sourceId: string) {
  if (!draft.value) return
  const body = { expected_revision: draft.value.revision_no, upserts: [], deletes: [{ source_id: sourceId }] }
  void mutate(() => nonprofitTaxJ6Api.patchDecisions(props.supplierId, props.periodId, draft.value!.id, body), 'decisions', next => groups.decided(-1, next.draft))
}
async function createPreview() {
  if (!draft.value || busy.value) return
  dropPreview()
  working.value = true
  clearError()
  const checked = unverified.value
  const scope = actionScope()
  const basis = () => [draft.value?.id, draft.value?.revision_no, current.value?.input_hash].join(':')
  const started = basis()
  try {
    const receipt = await nonprofitTaxJ6Api.preview(props.supplierId, props.periodId, draft.value.id, draft.value.revision_no)
    if (scope.foreign()) return
    // Podklady se během výpočtu doplnily, nebo se přehled právě načítá: výsledek by nemusel odpovídat tomu, co plocha ukazuje.
    if (loading.value || sourceStale.value || basis() !== started) {
      if (!sourceStale.value) notice(t('nonprofitTaxJ6.previewDropped'))
      return
    }
    if (!/^[a-f0-9]{64}$/.test(receipt.preview_hash)) throw new Error('nonprofitTaxJ6.errors.nonprofit_tax_preview_changed')
    preview.value = receipt
    // Náhled server vydal nad aktuálními podklady, starší ověření není potřeba. Doplnění během náhledu ale ověřit musí.
    if (unverified.value === checked) unverified.value = null
    previewKind.value = 'result'
    previewPageNo.value = 0
    await loadPreviewPage()
    if (scope.foreign()) return
    // Během načítání první stránky se přehled načetl znovu nebo se změnily podklady a náhled se zahodil. Náhled, který odmítl
    // server (vypršel), naopak vysvětlí záložka Náhled s tlačítkem pro nový.
    if (preview.value?.preview_token !== receipt.preview_token && (scope.reloaded() || !error.value)) {
      if (!error.value) notice(t('nonprofitTaxJ6.previewDropped'))
      return
    }
    active.value = 'preview'
    // Náhled stojí hluboko pod tlačítkem, které ho připravilo.
    await nextTick()
    // Píše-li uživatel mezitím v jiném panelu, klávesnici mu nebere.
    if (document.hasFocus()) focusTarget(mainTabList.value?.querySelector<HTMLElement>('[data-test=tab-preview]'))
  } catch (value) {
    if (scope.foreign()) return
    // Odmítnutí se týká konceptu, který plocha mezitím vyměnila za novější.
    if (loading.value || basis() !== started) notice(t('nonprofitTaxJ6.previewDropped'))
    else report(value)
  }
  finally { working.value = false }
}
function selectPreviewKind(kind: J6PreviewKind) {
  previewKind.value = kind
  previewPageNo.value = 0
  void loadPreviewPage()
}
// Rychlé přepínání záložek nebo stránek náhledu: starší odpověď nesmí přepsat novější.
async function loadPreviewPage() {
  if (!draft.value || !preview.value) return
  const request = ++previewPageRequest
  const scope = actionScope()
  const current = () => request === previewPageRequest && !scope.reloaded()
  try {
    const page = await nonprofitTaxJ6Api.previewPage(props.supplierId, props.periodId, draft.value.id,
      preview.value.preview_token, previewKind.value, previewPageNo.value)
    if (current()) previewPage.value = page
  } catch (value) { if (current()) report(value) }
}
/** Změnily se jen uložené záznamy období: náhled i seznam k odsouhlasení je potřeba připravit znovu. */
function unusedChanged() {
  dropPreview()
  notice(t('nonprofitTaxPeriodRecords.funding.unused.previewDropped'))
}
async function confirmAssessment(retry = false) {
  if (!draft.value || !preview.value || !acknowledged.value || !reason.value.trim() || (unused.value && !unusedAccepted.value) || busy.value) return
  if (!retry || !confirmRetry.value || confirmRetry.value.draftId !== draft.value.id) {
    confirmRetry.value = { draftId: draft.value.id, body: { expected_revision: draft.value.revision_no,
      expected_assessment_id: headConfirmedId.value, expected_preview_hash: preview.value.preview_hash,
      reason: reason.value.trim(), idempotency_key: idempotencyKey(),
      ...(unused.value?.hash ? { missing_funding_hash: unused.value.hash } : {}) } }
  }
  working.value = true
  confirming.value = true
  clearError()
  const scope = actionScope()
  try {
    await nonprofitTaxJ6Api.confirm(props.supplierId, props.periodId, confirmRetry.value.draftId, confirmRetry.value.body)
    confirming.value = false
    confirmRetry.value = null
    toast.success(t('nonprofitTaxJ6.toast.confirmed'))
    if (scope.foreign()) return
    envelope.value = null
    await loadOverview()
  } catch (value) {
    const status = (value as { response?: { status?: number } })?.response?.status
    if (status && status < 500) confirmRetry.value = null
    if (scope.foreign()) reportLate(value, scope.from)
    else report(value)
  } finally {
    working.value = false
    confirming.value = false
  }
}

/** Součet uznatelných částí čerpání mimo přípustné meze nákladu: o kolik zadání snížit nebo zvýšit. */
function overlapText(value: unknown): string {
  const error = (value as { response?: { data?: { error?: Record<string, unknown> } } }).response?.data?.error
  const sum = error?.overlap_sum_cents, max = error?.overlap_max_cents, min = error?.overlap_min_cents, capital = error?.overlap_capital_cents
  if (typeof error?.correction_excess_cents === 'number') return ' ' + t('nonprofitTaxJ6.errorCorrectionExcess', { excess: money(error.correction_excess_cents) })
  if (typeof sum !== 'number') return ''
  if (typeof min === 'number' && typeof capital === 'number') return ' ' + t('nonprofitTaxJ6.errorOverlapShort', { sum: money(sum), min: money(min), capital: money(capital) })
  if (typeof max !== 'number') return ''
  return ' ' + (typeof capital === 'number' ? t('nonprofitTaxJ6.errorOverlapCapital', { sum: money(sum), max: money(max), capital: money(capital) })
    : t('nonprofitTaxJ6.errorOverlap', { sum: money(sum), max: money(max) }))
}
function money(cents: number | null | undefined) {
  if (typeof cents !== 'number') return '-'
  return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(cents / 100)
}

const previewDisabled = computed(() => !capabilities.value?.can_preview || sourceStale.value || outdatedView.value || busy.value
  || legalState.value === 'conflict' || legalUnavailable.value)
/** Před náhledem ještě něco chybí (zjištění, druhy činnosti, rozhodnutí): náhled zůstává dostupný, ale není hlavní krok. */
const previewWaits = computed(() => props.previewBlocked || (current.value?.finding_count ?? 0) > 0 || !!progress.value?.draft && progress.value.draft !== 'none' && progress.value.draft.issue !== null
  || (groupsProgress.value?.state === 'complete' && (groupsProgress.value.missingKinds > 0 || groupsProgress.value.decided < groupsProgress.value.rows)))
const actions = computed<ActionItem[]>(() => [
  { key: 'open', label: t('nonprofitTaxJ6.openDraft'), icon: 'plus', tier: outdatedView.value || !profileValid.value || (current.value?.finding_count ?? 0) > 0 || latest.value?.status === 'confirmed' ? 'secondary' : 'primary', variant: 'primary',
    show: !draft.value, disabled: outdatedView.value || !profileValid.value || busy.value || !props.canManage || legalUnavailable.value || !serverAllows('open') || openNeedsSvj.value,
    disabledReason: serverReason('open') ?? (openNeedsSvj.value ? t('nonprofitTaxJ6.restore.needsSvj') : undefined), run: openDraft },
  // Po připraveném náhledu je hlavním krokem Potvrdit ve formuláři pod náhledem (důvod a zaškrtnutí), nový náhled je vedlejší.
  { key: 'preview', label: t('nonprofitTaxJ6.preview'), icon: 'eye', tier: preview.value || restorePrimary.value || outdatedView.value || coveredByRevision.value || previewWaits.value ? 'secondary' : 'primary', variant: 'primary',
    show: !!draft.value, disabled: previewDisabled.value,
    disabledReason: serverReason('preview'), run: createPreview },
  { key: 'restore', label: t('nonprofitTaxJ6.restore.open'), icon: 'uturn', tier: restorePrimary.value ? 'primary' : restoreRecommended.value ? 'secondary' : 'overflow', variant: restorePrimary.value ? 'primary' : 'warning',
    show: !!draft.value && props.canManage, disabled: !canRestore.value || !profileValid.value || changedElsewhere.value, disabledReason: restoreReason.value,
    run: () => { void openRestore() } },
  { key: 'reset', label: t('nonprofitTaxJ6.resetDraft'), icon: 'trash', tier: 'overflow', variant: 'danger',
    show: !!draft.value && props.canManage, disabled: !editable.value || changedElsewhere.value || busy.value || !profileValid.value || !resetFixesConflict.value || legalUnavailable.value || !serverAllows('reset'),
    disabledReason: serverReason('reset') ?? (editable.value && !resetFixesConflict.value ? t('nonprofitTaxJ6.restore.needsSvj') : undefined), run: askReset },
  // Zastaralá plocha úpravy nepustí: jediný další krok je nové načtení.
  { key: 'refresh', label: t('nonprofitTaxJ6.reload'), icon: 'cycle', tier: outdatedView.value ? 'primary' : 'secondary', ...(outdatedView.value ? { variant: 'primary' as const } : {}),
    disabled: busy.value || childWriting.value || groupRunning.value || groupOpen.value,
    disabledReason: refreshBlock(), run: () => { void requestOverview() } },
])

const groups = useJ6SourceGroups(() => ({ supplierId: props.supplierId, periodId: props.periodId, draft: draft.value }))
/** Nad tolik řádků trvá první část souhrnu kolem sekundy: spočítá se až tlačítkem v boxu. */
const AUTO_COUNT_ROWS = 10_000
const tooLargeToCount = computed(() => (current.value?.row_count ?? 0) > AUTO_COUNT_ROWS)
const groupsShown = computed(() => active.value === 'source' && sourceMode.value === 'groups')
/** Souhrn skupin pro box: jen nad aktuálním zachyceným snímkem, jinak by počty patřily starým podkladům. */
const groupsCountable = computed(() => props.canManage && !!draft.value && !loading.value && !stale.value && !unverified.value && !sourceStale.value && !rulesChanged.value
  && capabilities.value?.reason_code !== 'nonprofit_tax_draft_source_not_captured')
/** Potvrzená revize a koncept od potvrzení beze změny: kroky dokládá revize, počty box neukazuje. */
const coveredByRevision = computed(() => latest.value?.status === 'confirmed' && unchangedSinceRevision.value)
// Až po vykreslení plochy; otevřená karta Skupiny si celý souhrn načte sama.
watch([groupsCountable, groupsShown, () => draft.value?.id, () => draft.value?.revision_no], () => {
  if (groupsCountable.value && !groupsShown.value && !tooLargeToCount.value && !coveredByRevision.value) groups.ensureFirst()
}, { flush: 'post' })

/** Koncept se od potvrzení poslední revize nezměnil. Časy po sekundách: starší záznam nemusí mít zlomky. */
const unchangedSinceRevision = computed(() => !!draft.value && latest.value?.status === 'confirmed'
  && draft.value.updated_at.slice(0, 19) <= latest.value.created_at.slice(0, 19))
const legalStatus = computed(() => history.value.head.legal_status)
/** Odmítnutá akce ukázala změnu, o které přehled neví. Drží do dalšího načtení, obnova konceptu na revizi nic nemění. */
const refusedSinceOverview = ref(false)
const revisionDoubted = computed(() => refusedSinceOverview.value
  || (legalKnown.value && !legalUnavailable.value && legalStatus.value !== null && (legalProfile.value?.current?.kind ?? null) !== legalStatus.value.kind))
/** Potvrzená revize podle přehledu platí, i když vlastní koncept je starší. */
const revisionHolds = computed(() => coveredByRevision.value && !revisionDoubted.value && legalStatus.value?.conflict === false
  && latest.value?.snapshot_input_hash === current.value?.input_hash)
const LOCKED = 'nonprofit_tax_period_locked'
const draftProgress = computed<NonprofitTaxDraftState | 'none' | null>(() => {
  // Čtenář koncept nedostane a neověřený nebo zastaralý koncept o krocích nic nedokládá.
  if (!props.canManage || stale.value || unverified.value) return null
  const mine = draft.value
  if (!mine) return legalKnown.value ? 'none' : null
  const reasonCode = capabilities.value?.reason_code
  return {
    issue: pendingProposals.value > 0 ? 'proposals'
      : legalState.value === 'conflict' ? 'profileConflict'
      : reasonCode === 'nonprofit_tax_draft_source_not_captured' ? 'notCaptured'
      : rulesChanged.value ? 'rulesChanged' : sourceStale.value ? 'sourceStale' : null,
    unchangedSinceRevision: unchangedSinceRevision.value,
  }
})
const profileProgress = computed<NonprofitTaxProfileState | null>(() => {
  if (!legalKnown.value) return null
  if (legalUnavailable.value) return 'unavailable'
  // Nesoulad konceptu s potvrzeným profilem se řeší obnovou konceptu, profil sám je v pořádku.
  return legalProfile.value?.current ? 'confirmed' : 'missing'
})
const groupsProgress = computed<NonprofitTaxGroupsState>(() => {
  if (!groupsCountable.value) return { state: 'none' }
  const totals = groups.totals.value
  if (totals) return { state: 'complete', ...totals }
  if (!groups.isLoaded.value) return { state: tooLargeToCount.value ? 'partial' : 'none' }
  return { state: groups.loading.value ? 'loading' : groups.error.value !== null ? 'failed' : 'partial' }
})
const progress = computed<J6WorkspaceProgress | null>(() => {
  const source = current.value
  if (loading.value || !source || source.header.period.id !== props.periodId) return null
  const failed = overviewFailed.value
  return {
    supplierId: props.supplierId,
    periodId: props.periodId,
    outdated: outdatedView.value,
    locked: serverAction('open')?.code === LOCKED,
    profile: profileProgress.value,
    findings: failed ? null : source.finding_count,
    draft: draftProgress.value,
    groups: groupsProgress.value,
    preview: !!preview.value,
    assessment: failed ? null : { ...nonprofitTaxAssessmentState(history.value.head), revision: latest.value?.revision_no ?? 0, status: latest.value?.status ?? null, conversionRequired: !!latest.value?.conversion_required,
      sameSources: latest.value ? latest.value.snapshot_input_hash === source.input_hash : null, rejected: revisionDoubted.value },
    head: history.value.head,
    // Pořadí načtení: po obnově přehledu dřívější ověření neplatí, i když se otisky nezměnily (třeba jiný právní profil).
    signature: [overviewRuns.value, outdatedView.value, source.input_hash, latest.value?.id, latest.value?.status, draft.value?.id, draft.value?.revision_no, revisionDoubted.value, legalProfile.value?.current?.kind].join(':'),
  }
})
watch(progress, value => emit('progress', value), { immediate: true })

/** Přejde na místo, kde se krok boxu „Postup“ dělá. */
async function goToStep(action: NonprofitTaxStepAction) {
  if (action === 'count') return groups.ensureAll()
  if (action === 'findings') {
    // Zjištění našla až kontrola aktuálnosti: načtený přehled o nich ještě neví.
    if (!current.value?.finding_count) {
      const reason = refreshBlock()
      // Zápis a otevřený panel obnovu odloží. Běžící náhled nebo potvrzení by zahodila, proto se při nich vůbec nespustí.
      const postponed = childWriting.value || groupRunning.value || groupOpen.value
      if (!reason || postponed) await requestOverview()
      if (reason && (overviewPending || !postponed)) return void toast.info(reason)
    }
    return current.value?.finding_count ? showFindingRows() : undefined
  }
  if (action === 'proposals') return resolveGroupBlock('proposals')
  if ((action === 'restore' || action === 'openDraft') && busy.value) return void toast.info(t('nonprofitTaxJ6.refreshAfterWrite'))
  if (action === 'restore') return canRestore.value && profileValid.value ? openRestore() : focusTarget(profileSection.value)
  // Bez doloženého postavení se koncept založit nedá: nejdřív pole postavení.
  if (action === 'openDraft') {
    const open = actions.value.find(item => item.key === 'open')
    return open && !open.disabled ? openDraft() : focusTarget(profileSection.value)
  }
  if (tabsLocked()) return void toast.info(t('nonprofitTaxJ6.refreshAfterWrite'))
  if (action === 'activities') return openActivities()
  if (action === 'decisions') return showUndecided()
  if (action === 'preview' && !previewDisabled.value) return createPreview()
  if (action === 'confirm') return openConfirm()
  if (action === 'preview') return openTab('preview')
  if (action === 'history') return draft.value ? openTab('history') : focusTarget(historySection.value)
}
/** Během zápisu se záložky nepřepínají: klik v boxu to řekne, místo aby nic neudělal. */
const tabsLocked = () => (groupRunning.value || childWriting.value) && draft.value !== null
/** Ukáže místo kroku a nic nespustí. */
async function openStep(place: NonprofitTaxStepPlace) {
  if (place === 'sources') return focusTarget(sourcesSection.value)
  if (place === 'draft') return focusTarget(draftSection.value)
  if (tabsLocked()) return void toast.info(t('nonprofitTaxJ6.refreshAfterWrite'))
  if (place === 'activities') return openActivities()
  if (place === 'decisions') return openTab('source')
  if (place === 'preview') return openTab('preview')
  if (place === 'history') return draft.value ? openTab('history') : focusTarget(historySection.value)
}
const sourcesPanel = ref<{ $el: HTMLElement } | null>(null), sourcesSection = computed(() => sourcesPanel.value?.$el ?? null)
const draftPanel = ref<{ $el: HTMLElement } | null>(null), draftSection = computed(() => draftPanel.value?.$el ?? null)
const profileSection = ref<HTMLElement | null>(null)
const historySection = ref<HTMLElement | null>(null)
async function openTab(tab: Tab) {
  await selectTab(tab)
  await nextTick()
  focusTarget(mainTabList.value?.querySelector<HTMLElement>('[aria-selected="true"]'))
}
const confirmForm = ref<HTMLElement | null>(null)
const confirmReason = ref<HTMLTextAreaElement | null>(null)
/** Formulář potvrzení je až pod tabulkou výsledku: posunout na něj a klávesnici předat prvnímu poli. Bez náhledu jen záložka. */
async function openConfirm() {
  await selectTab('preview')
  await nextTick()
  if (!confirmForm.value) return openTab('preview')
  confirmForm.value.scrollIntoView?.({ block: 'start', behavior: 'smooth' })
  confirmReason.value?.focus({ preventScroll: true })
}
/** Podklady po řádcích jen s nerozhodnutými řádky (filtr tabulky žije v adrese). */
async function showUndecided() {
  if (groupRunning.value || childWriting.value) return
  await router.replace({ query: sourceFilterToQuery(route.query, { decided: 'no' }) }).catch(() => {})
  sourceMode.value = 'rows'
  await openTab('source')
}
defineExpose({ goToStep, openStep, markChanged: () => { changedElsewhere.value = true } })

watch(manualMethod, () => {
  // Bez konceptu nebo se zamčeným profilem ukáže výběr, co převezme založení nebo reset s ruční metodou.
  if (!draft.value || profileLocked.value) syncProfileFields()
})
/** Zopakuje odložené ověření konceptu; čekající načtení přehledu koncept ověří samo. */
function recheckDraft() {
  const source = unverified.value?.source
  if (busy.value || !source || overviewPending) return
  if (current.value?.input_hash === source.input_hash) void refreshDraft(source)
}
watch(busy, recheckDraft)
watch(() => props.reloadKey, () => {
  void requestOverview()
})
// Volba „zdaněno“ storna daru na majetek se po změně faktů (osvobození, jiný účel) nesmí odeslat skrytě.
onMounted(() => {
  void loadOverview()
  // Názvy druhů činnosti pro souhrn činností v náhledu; bez číselníku zůstane zástupný text s id.
  void loadActivityKinds().then(value => { activityKinds.value = value }).catch(() => undefined)
})
</script>

<template>
  <div class="space-y-6">
    <header>
      <h1 class="text-2xl font-semibold" data-test="workspace-title">{{ heading }}</h1>
      <p class="mt-2 max-w-4xl text-sm text-neutral-600">{{ t('nonprofitTaxJ6.scope') }}</p>
    </header>
    <ActionBar :actions="actions" />
    <p v-if="error" role="alert" class="rounded-lg border border-danger-300 bg-danger-50 p-4 text-danger-700">{{ error }}</p>
    <button v-if="error && errorField && undeclaredActivity" type="button" data-test="error-declare-activity" class="text-sm font-medium text-primary-600 hover:underline" @click="openActivities">
      {{ t('nonprofitTaxJ6.declareActivity') }} →
    </button>
    <RouterLink v-if="error && errorEntry" :to="journalEntryLink(errorEntry)" data-test="error-entry" class="inline-block text-sm font-medium text-primary-600 hover:underline">
      {{ t('nonprofitTaxJ6.sourceFindings.openEntry') }} →
    </RouterLink>
    <J6JointChangeNotice v-if="error && jointChange" :joint="jointChange" />
    <p v-if="outdatedView" class="rounded-lg border border-warning-300 bg-warning-50 p-4 text-warning-800">{{ t('nonprofitTaxJ6.stale') }}</p>
    <p v-if="overviewHeld && !outdatedView" data-test="overview-held" role="status" class="rounded-lg border border-warning-300 bg-warning-50 p-4 text-warning-800">{{ t('nonprofitTaxJ6.overviewHeld') }}</p>
    <p v-if="rulesChanged && !outdatedView" data-test="rules-changed" class="rounded-lg border border-warning-300 bg-warning-50 p-4 text-warning-800">{{ t('nonprofitTaxJ6.rulesChanged') }}</p>

    <StepListLayout>
    <template #steps><slot name="progress" /></template>
    <StepPanel v-if="current" ref="sourcesPanel" tabindex="-1" :title="t('nonprofitTaxJ6.currentSource')"
      :description="`${dateLabel(lang, current.header.period.starts_on)} – ${dateLabel(lang, current.header.period.ends_on)} · ${current.header.ruleset}`">
      <template #aside>
        <div class="flex flex-wrap items-center gap-2 text-sm" data-test="sources-state" role="status">
          <template v-if="sourcesComplete">
            <StatusBadge tone="neutral">{{ t('nonprofitTaxJ6.rows', { count: sourceRows }, sourceRows) }}</StatusBadge>
            <StatusBadge tone="success">{{ t('nonprofitTaxJ6.sourceComplete') }}</StatusBadge>
          </template>
          <template v-else>
            <span class="text-warning-800">{{ sourcesText }}</span>
            <button v-if="!findingsPanel?.rowsShown" type="button" data-test="show-finding-rows" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="findingsPanel?.loading" @click="showFindingRows">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.eye" /></svg>{{ t('nonprofitTaxJ6.sourceFindings.showLines') }}
            </button>
          </template>
        </div>
      </template>
      <p v-if="latest" data-test="latest" class="text-sm">
        {{ t('nonprofitTaxJ6.latestRevision', { revision: latest.revision_no }) }} · {{ t('nonprofitTaxJ6.status.' + latest.status) }}
        <template v-if="latest.summary"> · {{ t('nonprofitTaxJ6.assessedResult') }}: <span class="font-mono">{{ money(latest.summary.assessed_result_cents) }}</span></template>
        <template v-if="latest.conversion_required"> · {{ t('nonprofitTaxJ6.conversionRequired') }}</template>
        <template v-if="latest.legal_profile"> · <span data-test="latest-legal-profile">{{ t('nonprofitTaxJ6.legalProfile.latest', { revision: latest.legal_profile.revision_no }) }}</span></template>
      </p>
      <J6SourceFindings v-if="current.finding_count > 0 || findingsPanel?.held" ref="findingsPanel" :key="props.supplierId + ':' + props.periodId" :current-hash="current.input_hash" :supplier-id="props.supplierId" :period-id="props.periodId" :autoload="props.showFindings" :bulk="props.showBulk" @classified="sourcesClassified" />
      <div v-if="props.canManage" data-test="legal-profile-status" role="status"
        :class="['rounded-lg border p-3 text-sm', legalState === 'conflict' ? 'border-warning-300 bg-warning-50 text-warning-800' : 'border-neutral-200 bg-neutral-50 text-neutral-700']">
        <template v-if="legalState === 'conflict'">
          <p class="font-medium">{{ t('nonprofitTaxJ6.legalProfile.conflictTitle') }}</p>
          <p v-if="svjModuleConflict" class="mt-1">{{ t('nonprofitTaxJ6.legalProfile.svjModule', { draft: draftPostureLabel }) }}</p>
          <p v-else class="mt-1">{{ t('nonprofitTaxJ6.legalProfile.conflict', { draft: draftPostureLabel, profile: t('nonprofitTaxJ6.profiles.' + (legalProfile?.current?.kind ?? 'documented')) }) }}</p>
        </template>
        <p v-else-if="legalState === 'pinned_same_kind_outdated'">{{ t(restoreRecommended ? 'nonprofitTaxJ6.legalProfile.outdatedRestore' : 'nonprofitTaxJ6.legalProfile.outdated', { pinned: legalProfile?.pinned?.revision_no ?? 0, current: legalProfile?.current?.revision_no ?? 0 }) }}</p>
        <p v-else-if="legalState === 'unavailable' || legalProfile?.error" data-test="legal-profile-error">{{ t('nonprofitTaxJ6.legalProfile.unavailable', { message: legalUnavailableReason }) }}</p>
        <p v-else-if="legalState === 'manual' && legalProfile?.current && legalProfile.pinnable">{{ t(restoreRecommended ? 'nonprofitTaxJ6.legalProfile.unpinnedRestore' : 'nonprofitTaxJ6.legalProfile.unpinned', { current: legalProfile.current.revision_no }) }}</p>
        <p v-else-if="profileLocked">{{ t('nonprofitTaxJ6.legalProfile.adopted', { revision: lockedRevision }) }}</p>
        <p v-else>{{ t('nonprofitTaxJ6.legalProfile.none') }}</p>
        <div class="mt-2 flex flex-wrap items-center gap-3">
          <button v-if="canPinLegalProfile" type="button" data-test="legal-profile-pin" :class="btnOutline('success')" class="whitespace-nowrap" :disabled="busy || !serverAllows('pin')" @click="pinLegalProfile">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.legalProfile.pin') }}
          </button>
          <RouterLink :to="{ name: 'accounting-nonprofit-dppo', query: { period: String(props.periodId), step: 'profile' } }" data-test="legal-profile-link" class="whitespace-nowrap text-xs font-medium text-primary-600 hover:underline">
            {{ profileLocked ? t('nonprofitTaxJ6.legalProfile.open') : t('nonprofitTaxJ6.legalProfile.confirm') }} →
          </RouterLink>
        </div>
        <p v-if="canPinLegalProfile && serverReason('pin')" data-test="legal-profile-pin-reason" class="mt-1 text-xs">{{ serverReason('pin') }}</p>
      </div>
      <div v-if="props.canManage && draft && sourceStale" data-test="source-stale" role="status" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">
        <p>{{ t('nonprofitTaxJ6.restore.staleSources') }}</p>
      </div>
      <div v-if="unverified?.failed" data-test="draft-unverified" role="alert" class="space-y-2 rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">
        <p>{{ t('nonprofitTaxJ6.draftUnverified') }}</p>
        <button type="button" data-test="draft-verify" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="busy || verifying" @click="verifyDraft">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitTaxJ6.draftVerify') }}
        </button>
      </div>
      <J6DraftRestorePanel v-if="props.canManage && draft && restoreOpen" ref="restorePanel" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="draft"
        :body="restoreBody" :disabled="!canRestore || !profileValid" @restored="adoptChanged" @close="restoreOpen = false; restoreBusy = false"
        @failed="report" @busy="(value: boolean) => { restoreBusy = value }" @writing="restoreWritingChanged" />
      <J6CarryProposals v-if="props.canManage && draft && pendingProposals > 0" ref="proposalsPanel" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="draft"
        :count="pendingProposals" :disabled="!editable || busy || !serverAllows('resolve')" :disabled-reason="serverReason('resolve')" @resolved="adoptChanged" @failed="report"
        @busy="(value: boolean) => { proposalsBusy = value }" @writing="proposalsWritingChanged" />
      <div ref="profileSection" tabindex="-1" class="grid gap-3 md:grid-cols-2">
        <label :class="formLabel">{{ t('nonprofitTaxJ6.profile') }}
          <select ref="profileSelect" v-model="profileKind" data-test="profile-kind" :class="formInput" class="mt-1" :disabled="!canManage || profileLocked || (!!draft && !editable)">
            <option value="">{{ t('nonprofitTaxJ6.choose') }}</option>
            <option v-for="kind in ['narrow_vpp','broad_vpp','non_vpp','svj','documented']" :key="kind" :value="kind">{{ t('nonprofitTaxJ6.profiles.' + kind) }}</option>
          </select>
        </label>
        <label v-if="profileKind === 'documented'" class="text-sm">{{ t('nonprofitTaxJ6.entityKind') }}
          <input v-if="profileLocked || !canManage" :value="entityKindLabel" data-test="entity-kind" :class="formInput" class="mt-1" disabled />
          <select v-else v-model="entityKind" data-test="entity-kind" :class="formInput" class="mt-1">
            <option value="">{{ t('nonprofitTaxJ6.choose') }}</option>
            <option v-for="kind in ['narrow_vpp','broad_vpp','non_vpp','svj']" :key="kind" :value="kind">{{ t('nonprofitTaxJ6.profiles.' + kind) }}</option>
          </select>
        </label>
        <label :class="formLabel" class="md:col-span-2">{{ t('nonprofitTaxJ6.profileEvidence') }}
          <textarea v-model="profileEvidence" data-test="profile-evidence" rows="2" maxlength="2000" :class="formTextarea" class="mt-1"
            :disabled="!canManage || profileLocked" :placeholder="profileLocked && !profileEvidence ? t('nonprofitTaxJ6.legalProfile.evidenceFromProfile') : undefined" />
        </label>
        <label class="inline-flex items-center gap-2 text-sm text-neutral-700 md:col-span-2">
          <ToggleSwitch v-model="manualMethod" data-test="manual-method" :disabled="!canManage" :label="t('nonprofitTaxJ6.manualMethod')" />{{ t('nonprofitTaxJ6.manualMethod') }}
        </label>
        <template v-if="manualMethod">
          <label :class="formLabel">{{ t('nonprofitTaxJ6.methodBasis') }}<textarea v-model="methodBasis" :disabled="!canManage" rows="2" maxlength="2000" :class="formTextarea" class="mt-1" /></label>
          <label :class="formLabel">{{ t('nonprofitTaxJ6.methodEvidence') }}<textarea v-model="methodEvidence" :disabled="!canManage" rows="2" maxlength="2000" :class="formTextarea" class="mt-1" /></label>
        </template>
      </div>
    </StepPanel>

    <J6PeriodRecordsPanel v-if="current && !loading" ref="recordsPanel" :key="props.supplierId + ':' + props.periodId" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="draft"
      :can-manage="props.canManage" :disabled="recordsBlocked" :disabled-reason="recordsReason" :busy="busy" :locked="recordsLocked" :leave-report="groupLeaveReport"
      @changed="adoptChanged" @started="clearError" @failed="report" @outdated="recordsOutdated" @busy="(value: boolean) => { recordsBusy = value }" @writing="recordsWritingChanged" @cancelled="stopSuggestions(); periodStored(); proposalsPanel?.reload()" @planned="stopSuggestions" @stored="periodStored" @assess="assessSaved" />
    <template v-if="draft">
      <StepPanel ref="draftPanel" tabindex="-1" :title="t('nonprofitTaxJ6.draft', { id: draft.id })" :description="t('nonprofitTaxJ6.revision', { revision: draft.revision_no })">
        <template #aside><StatusBadge :tone="capabilities?.source_complete ? 'success' : 'warning'">{{ capabilities?.source_complete ? t('nonprofitTaxJ6.sourceComplete') : t('nonprofitTaxJ6.sourceIncomplete') }}</StatusBadge></template>
      </StepPanel>
      <div ref="mainTabList" role="tablist" class="flex gap-1 overflow-x-auto border-b border-neutral-200" :aria-label="t('nonprofitTaxJ6.sections')">
        <button v-for="tab in TABS" :key="tab" type="button" v-bind="mainTabs.tab(tab)" :data-test="'tab-' + tab"
          class="inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap border-b-2 px-4 py-2 text-sm transition" :class="tabClass(active === tab)" @click="selectTab(tab)" @keydown="mainTabs.onKeydown">
          {{ t('nonprofitTaxJ6.tabs.' + tab) }}
        </button>
      </div>

      <div v-if="active !== 'history'" v-bind="mainTabs.panel(active)">
      <div v-if="active === 'source' && !stale" role="tablist" class="mb-3 flex gap-1 overflow-x-auto border-b border-neutral-200" :aria-label="t('nonprofitTaxJ6.groups.view')">
        <button v-for="mode in SOURCE_MODES" :key="mode" type="button" v-bind="sourceTabs.tab(mode)" :data-test="'source-mode-' + mode"
          class="inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap border-b-2 px-4 py-2 text-sm transition disabled:cursor-not-allowed disabled:opacity-60" :class="tabClass(sourceMode === mode)"
          :disabled="groupRunning" @click="selectSourceMode(mode)" @keydown="sourceTabs.onKeydown">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="mode === 'rows' ? ICONS.list : ICONS.table" /></svg>{{ t('nonprofitTaxJ6.groups.modes.' + mode) }}
        </button>
      </div>
      <J6SourceGroups v-if="active === 'source' && !stale && sourceMode === 'groups'" v-bind="sourceTabs.panel('groups')" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="draft"
        :capabilities="capabilities" :schema="envelope?.decision_schema ?? null" :editable="editable" :outdated="outdatedView" :busy="busy" :source="groups" :reload-token="sourceKey" :no-suggestions="noSuggestions"
        :resolvable="groupResolvable" :restore-disabled="!canRestore || !profileValid" :restore-reason="restoreReason"
        @changed="adoptGroups" @failed="report" @running="groupRunningChanged" @open="groupOpenChanged" :leave-report="groupLeaveReport" @started="clearError" @period-records="(mode, group, label) => recordsPanel?.open(mode, { group }, false, label)" @show-rows="showGroupRows" @resolve="resolveGroupBlock" @declare-activity="openActivities" />
      <J6SourceTable v-else-if="active === 'source' && !stale" v-bind="sourceTabs.panel('rows')" ref="sourceTable" :key="sourceKey" :supplier-id="props.supplierId" :period-id="props.periodId" :draft-id="draft.id"
        :as-of="periodEnd" :editable="editable" @assess="assessSource" @rows="sourceLoaded" @failed="report" />

      <section v-else-if="active === 'decisions'" class="space-y-4">
        <p v-if="collectionState === 'loading' && !decisions.length" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.loading') }}</p>
        <EmptyState v-else-if="collectionState === 'loaded' && !decisions.length && !collectionBack.length" data-test="decisions-empty" icon="clipboardCheck" :title="t('nonprofitTaxJ6.noDecisions')" :message="t('nonprofitTaxJ6.noDecisionsHint')" dense boxed />
        <article v-for="row in decisions" :key="row.source_id" data-test="decision-row" class="rounded-lg border border-neutral-200 bg-surface p-4">
          <div class="flex flex-wrap items-start justify-between gap-2"><div><strong>{{ sourceLabel(row.source_id) }}</strong><p class="text-sm">{{ [titleLabel(t, te, row.payload.title), regimeLabel(t, te, row.payload.final_regime)].filter(Boolean).join(" · ") }}</p><p class="text-sm text-neutral-600">{{ row.payload.evidence }}</p></div><div class="flex flex-wrap gap-2"><button type="button" :class="btnOutline('neutral')" @click="editDecision(row)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.edit" /></svg>{{ t('nonprofitTaxJ6.edit') }}</button><button type="button" :class="btnOutline('danger')" :disabled="!editable" @click="deleteDecision(row.source_id)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.trash" /></svg>{{ t('nonprofitTaxJ6.remove') }}</button></div></div>
        </article>
        <div class="flex flex-wrap gap-2"><button type="button" data-test="decisions-previous" :class="btnOutline('neutral')" :disabled="!collectionBack.length" @click="collectionPrevious"><svg class="h-4 w-4 shrink-0 rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.previous') }}</button><button type="button" data-test="decisions-next" :class="btnOutline('neutral')" :disabled="!collectionAfter" @click="collectionNext"><svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}</button></div>
      </section>

      <J6ActivitiesPanel v-else-if="active === 'activities'" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="draft" :editable="editable" :busy="busy"
        @changed="adoptPanel" @failed="report" @busy="childBusy" />
      <J6FundingPanel v-else-if="active === 'pools' || active === 'links'" :key="active" :as-of="periodEnd" :section="active" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="draft"
        :editable="editable" :busy="busy" :period-token="periodToken" @changed="adoptPanel" @failed="report" @busy="childBusy" @stored="fundingStored" />

      <section v-else-if="active === 'preview'" class="space-y-4">
        <div v-if="!preview" data-test="no-preview" class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-4 text-sm text-neutral-600">
          <p>{{ t('nonprofitTaxJ6.noPreview') }}</p>
          <button type="button" data-test="preview-again" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="previewDisabled" @click="createPreview">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.eye" /></svg>{{ t('nonprofitTaxJ6.preview') }}
          </button>
          <p v-if="previewDisabled && serverReason('preview')" class="text-xs">{{ serverReason('preview') }}</p>
        </div>
        <template v-else>
          <StepPanel :title="t('nonprofitTaxJ6.previewSummary')"><J6PreviewTables :kind="previewKind" :rows="[]" :summary="preview.summary" summary-only /></StepPanel>
          <div v-for="warning in preview.warnings ?? []" :key="warning.code + warning.account_code" role="status" data-test="preview-warning" class="space-y-2 rounded-lg border border-warning-300 bg-warning-50 p-4 text-sm text-warning-800">
            <p>{{ t('nonprofitTaxJ6.previewWarnings.' + warning.code, { account: warning.account_code, count: warning.count, amount: money(warning.amount_cents) }) }}</p>
            <ul class="max-h-80 space-y-1 overflow-y-auto">
              <li v-for="row in warning.rows" :key="row.source_id + '|' + (row.funding_source_id ?? '')"><strong class="whitespace-nowrap">{{ money(row.amount_cents) }}</strong> · <template v-if="row.funding_source_id">{{ journalLineLabel(t, lang, row.funding_source_id, contextMap(preview.lines)[row.funding_source_id]) }} → </template>{{ journalLineLabel(t, lang, row.source_id, contextMap(preview.lines)[row.source_id]) }}<template v-if="row.max_cents !== undefined"> · {{ t('nonprofitTaxJ6.previewWarnings.zeroOverlapRange', { max: money(row.max_cents) }) }}</template></li>
            </ul>
            <p v-if="warning.count > warning.rows.length" class="text-xs">{{ t('nonprofitTaxJ6.previewWarnings.' + (warning.code === 'funding_zero_overlap' ? 'moreLinks' : 'more'), { count: warning.count - warning.rows.length, account: warning.account_code }) }}</p>
          </div>
          <div role="tablist" class="flex gap-1 overflow-x-auto border-b border-neutral-200" :aria-label="t('nonprofitTaxJ6.previewSections')">
            <button v-for="kind in PREVIEW_KINDS" :key="kind" type="button" v-bind="previewTabs.tab(kind)" :data-test="'preview-kind-' + kind"
              class="inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap border-b-2 px-4 py-2 text-sm transition" :class="tabClass(previewKind === kind)" @click="selectPreviewKind(kind)" @keydown="previewTabs.onKeydown">{{ t('nonprofitTaxJ6.previewKinds.' + kind) }}</button>
          </div>
          <div v-bind="previewTabs.panel(previewKind)" class="space-y-4">
          <J6PreviewTables :kind="previewKind" :rows="previewPage?.rows ?? []" :activity-kinds="activityKinds" :lines="contextMap(previewPage?.lines)" :assessments="contextMap(previewPage?.assessments)" />
          <div class="flex flex-wrap gap-2"><button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="previewPageNo === 0" @click="previewPageNo--; loadPreviewPage()"><svg class="h-4 w-4 shrink-0 rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.previous') }}</button><button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="previewPage?.next_page == null" @click="previewPageNo = previewPage?.next_page ?? previewPageNo; loadPreviewPage()"><svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}</button></div>
          </div>
          <J6PeriodFundingMissing v-if="unused" :key="preview.preview_token" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="draft" :initial="unused" :editable="editable && !sourceStale && !outdatedView" :busy="busy"
            @changed="adoptPanel" @done="unusedChanged(); fundingStored()" @failed="report" @busy="childBusy" />
          <div v-if="props.canManage" ref="confirmForm" class="rounded-lg border border-neutral-200 bg-surface p-4 space-y-3"><p class="text-sm text-warning-700">{{ t('nonprofitTaxJ6.freshConfirm') }}</p><label :class="formLabel">{{ t('nonprofitTaxJ6.reason') }}<textarea ref="confirmReason" v-model="reason" data-test="confirm-reason" rows="2" maxlength="2000" :class="formTextarea" class="mt-1" /></label><label class="flex items-start gap-2 text-sm"><input v-model="acknowledged" data-test="confirm-ack" type="checkbox" class="mt-1" /><span>{{ t('nonprofitTaxJ6.acknowledge') }}</span></label><label v-if="unused" class="flex items-start gap-2 text-sm"><input v-model="unusedAccepted" data-test="confirm-unused" type="checkbox" class="mt-1" /><span>{{ t('nonprofitTaxPeriodRecords.funding.unused.accept', { count: unused.count }) }}</span></label><div class="flex flex-wrap gap-2"><button type="button" data-test="confirm" class="whitespace-nowrap" :class="btnFilled('success')" :disabled="!reason.trim() || !acknowledged || (!!unused && !unusedAccepted) || busy || sourceStale || outdatedView || !serverAllows('confirm')" @click="confirmAssessment(false)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.confirm') }}</button><button v-if="confirmRetry" type="button" data-test="confirm-retry" class="whitespace-nowrap" :class="btnOutline('warning')" @click="confirmAssessment(true)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitTaxJ6.retryExact') }}</button></div><p v-if="confirming" role="status" data-test="confirm-running" class="text-sm text-neutral-700">{{ t('nonprofitTaxJ6.confirmRunning') }}</p></div>
        </template>
      </section>
      </div>
    </template>

    <div v-if="active === 'history' || !draft" ref="historySection" tabindex="-1" v-bind="draft ? mainTabs.panel('history') : {}">
    <J6HistoryPanel :key="historyKey" :supplier-id="props.supplierId" :period-id="props.periodId"
      :history="history" :can-manage="props.canManage" :busy="busy" :as-of="periodEnd"
      @update:history="value => { history = value }" @notice="notice" @started="clearError" @changed="requestOverview" @failed="report" @writing="childBusy" />
    </div>

    <p v-if="loading" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.loading') }}</p>
    </StepListLayout>
    <J6DecisionEditor v-if="draft && editorTarget" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="draft"
      :schema="envelope?.decision_schema ?? null" :editable="editable" :busy="busy" :target="editorTarget" :error="error" :error-field="errorField" :error-code="errorCode" :can-restore="canRestore && profileValid" @restore="restoreFromEditor"
      @saved="decisionSaved" @failed="report" @busy="childBusy" @close="editorTarget = null" />
    <ConfirmDialog v-if="resetAsk" data-test="reset-dialog" :title="t('nonprofitTaxJ6.resetTitle')" :message="t('nonprofitTaxJ6.resetWarning')"
      :confirm-label="t('nonprofitTaxJ6.resetDraft')" variant="danger" :busy="busy" @confirm="resetDraft" @cancel="resetAsk = false" />
  </div>
</template>
