<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { apiErrorMessage } from '@/api/errors'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { DimensionValue } from '@/api/dimensions'
import type {
  J6AssessmentHistoryPage, J6AssessmentSummary, J6CurrentSourceHeader, J6DecisionRow, J6LineContext, J6DraftEnvelope,
  J6DraftOpenRequest, J6LegalProfileStatus, J6PreviewKind,
  J6PreviewPage, J6PreviewReceipt, J6ProfileKind, J6TaxDecision, J6CurrentDraft, J6DraftAction, J6JointChange,
  J6SourceFilter,
} from '@/api/nonprofitTaxJ6Types'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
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
import J6PreviewTables from './J6PreviewTables.vue'
import J6SourceFindings from './J6SourceFindings.vue'
import J6SourceGroups from './J6SourceGroups.vue'
import J6SourceTable from './J6SourceTable.vue'
import { mergeJ6Envelope } from './j6Envelope'
import { dateLabel, journalLineLabel, loadActivityKinds, regimeLabel, titleLabel } from './j6Labels'
import { contextMap, sourceFilterToQuery, type J6SourceView } from './j6SourceView'
import type { J6GroupBlock } from './j6SourceGroups'

const props = defineProps<{ supplierId: number; periodId: number; canManage: boolean; reloadKey: number; showFindings?: boolean; showBulk?: boolean }>()
const { t, te, locale } = useI18n()
const toast = useToast()
const lang = computed(() => locale.value)
const PAGE_LIMIT = 100
const PREVIEW_KINDS: J6PreviewKind[] = ['result', 'activity', 'decision', 'coverage', 'usage', 'funding_reference', 'funding_history']
const TABS = ['source', 'decisions', 'activities', 'pools', 'links', 'preview', 'history'] as const
type Tab = 'source' | 'decisions' | 'activities' | 'pools' | 'links' | 'preview' | 'history'

const loading = ref(false)
const busy = ref(false)
const error = ref('')
/** Pole rozhodnutí, ke kterému server poslední chybu přiřadil (`error.field`); editor ji ukáže u pole místo obecného boxu. */
const errorField = ref<{ field: string; source_id: string | null } | null>(null)
/** Kód poslední chyby serveru; editor podle něj nezopakuje chybu, kterou už ukazuje u pole (zastaralá nabídka přijetí). */
const errorCode = ref<string | null>(null)
/** Řádek společné alokace, který v deníku nesouhlasí s alokací (409 nonprofit_tax_joint_changed s `error.joint`). */
const jointChange = ref<J6JointChange | null>(null)
const stale = ref(false)
const current = ref<J6CurrentSourceHeader | null>(null)
const envelope = ref<J6DraftEnvelope | null>(null)
const history = ref<J6AssessmentHistoryPage>({ head: { assessment_id: null, revision_no: 0, status: null }, rows: [], after: null })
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
let overviewPending = false
const route = useRoute()
const router = useRouter()
const decisions = ref<J6DecisionRow[]>([])
/** Doklad a popis řádků seznamu rozhodnutí podle současného deníku (ze stránky rozhodnutí). */
const decisionLines = ref<Record<string, J6LineContext>>({})
const collectionAfter = ref<string | null>(null)
const collectionCursor = ref<string | null>(null)
const collectionBack = ref<(string | null)[]>([])

/** Řádek otevřený v editoru rozhodnutí (boční panel nad podklady); null = editor zavřený. */
const editorTarget = ref<{ source_id: string; payload: J6TaxDecision | null; view: J6SourceView | null } | null>(null)

const activityKinds = ref<DimensionValue[]>([])
const preview = ref<J6PreviewReceipt | null>(null)
const previewKind = ref<J6PreviewKind>('result')
const previewPage = ref<J6PreviewPage | null>(null)
const previewPageNo = ref(0)
const reason = ref('')
const acknowledged = ref(false)
const confirmRetry = ref<{ draftId: number; body: { expected_revision: number; expected_assessment_id: number | null; reason: string; idempotency_key: string } } | null>(null)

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
const canPinLegalProfile = computed(() => !!draft.value && editable.value && !!legalProfile.value?.pinnable)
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
const restoreRecommended = computed(() => legalState.value === 'conflict' || sourceStale.value || rulesChanged.value)
const canRestore = computed(() => !!draft.value && editable.value && !busy.value && !legalUnavailable.value
  && resetFixesConflict.value && serverAllows('restore'))
// Konflikt s modulem SVJ bez potvrzeného profilu: reset převezme jen postavení vybrané ve formuláři.
const svjModuleConflict = computed(() => legalState.value === 'conflict' && !legalProfile.value?.current)
const svjPostureChosen = computed(() => manualMethod.value ? profileKind.value === 'documented' && entityKind.value === 'svj' : profileKind.value === 'svj')
const resetFixesConflict = computed(() => !svjModuleConflict.value || svjPostureChosen.value)
// Bez konceptu a profilu se zapnutým modulem SVJ server založení s jiným postavením odmítne (J6LegalProfileMatch::adopt).
const openNeedsSvj = computed(() => !draft.value && !legalProfile.value?.current && legalProfile.value?.svj_module === true && !svjPostureChosen.value)
// Proč nejde otevřít obnovu: důvod serveru, jinak postavení ve formuláři, které konflikt s modulem SVJ neodstraní.
const restoreReason = computed(() => serverReason('restore')
  ?? (draft.value && editable.value && !resetFixesConflict.value ? t('nonprofitTaxJ6.restore.needsSvj') : undefined))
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
  'nonprofit_tax_draft_rules_changed',
  'nonprofit_tax_legal_profile_conflict', 'nonprofit_tax_legal_profile_mismatch', 'nonprofit_tax_legal_profile_missing',
  'nonprofit_tax_draft_proposals_pending', 'nonprofit_tax_draft_source_stale', 'nonprofit_tax_restore_plan_changed',
  'nonprofit_tax_restore_preview_not_found', 'nonprofit_tax_draft_proposal_not_applicable', 'nonprofit_tax_draft_proposal_not_found',
  'nonprofit_tax_draft_proposal_conflict',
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
function report(value: unknown) {
  const code = codeOf(value)
  errorField.value = fieldOf(value)
  errorCode.value = code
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
  if (code === 'nonprofit_tax_preview_not_found') {
    preview.value = null
    previewPage.value = null
    previewPageNo.value = 0
    acknowledged.value = false
  }
  // Chyba z klienta API bez odpovědi serveru nese klíč překladu (např. strop stránky): ukázat text, ne klíč.
  const local = !code && value instanceof Error && value.message.startsWith('nonprofitTaxJ6.') && te(value.message) ? t(value.message) : undefined
  const translated = local ?? (code && knownErrors.has(code) ? t('nonprofitTaxJ6.errors.' + code) : undefined)
  // Hláška zámku daru může vypsat období, která je nutné nejdřív odvolat; bez ní by uživatel nevěděl, jak dál.
  // Hlášku bez seznamu období nahradí překlad.
  const listsPeriods = code === 'nonprofit_tax_gift_election_locked' && /\d{4}-\d{2}-\d{2}/.test(apiErrorMessage(value, ''))
  // Chyba řádku (`error.source_id`) z náhledu nebo potvrzení: k hlášce serveru připojit, kterého řádku podkladu se týká.
  const rowId = sourceIdOf(value)
  // Nesouhlas se společnou alokací: náprava v jazyce uživatele, alokaci a řádek s odkazy ukáže J6JointChangeNotice.
  const joint = jointChange.value
  const message = joint
    ? t('nonprofitTaxJ6.jointChange.' + (joint.remedy === 'rebook' ? 'rebookIntro' : joint.reason === 'missing' ? 'missingIntro' : 'changedIntro'))
    : code === 'nonprofit_tax_facts_incomplete' || listsPeriods
      ? apiErrorMessage(value, translated) + (rowId ? ' ' + t('nonprofitTaxJ6.errorRow', { id: sourceLabel(rowId) }) : '')
      : translated ?? apiErrorMessage(value)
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
}
/** Smaže hlášku na začátku akce nebo přehledu a zneplatní čekající obnovu stavu profilu. */
function clearError() {
  errorGeneration++
  screenGeneration++
  error.value = ''
  errorField.value = null
  errorCode.value = null
  jointChange.value = null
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
  preview.value = null
  previewPage.value = null
  previewPageNo.value = 0
  acknowledged.value = false
}
function adopt(next: J6DraftEnvelope, keepSource = false) {
  // Odpověď úpravy nezjišťuje zastarání podkladů ani změnu pravidel; u téhož snímku platí dříve zjištěný stav.
  envelope.value = mergeJ6Envelope(envelope.value, next)
  legalProfile.value = next.legal_profile
  legalKnown.value = true
  stale.value = false
  confirmRetry.value = null
  invalidatePages(keepSource)
}
/** Hláška panelu historie (kurzor zastaral); listování historií nemění koncept, obnovený stav profilu dál platí. */
function historyNotice(message: string) {
  errorGeneration++
  error.value = message
  errorField.value = null
  errorCode.value = null
  jointChange.value = null
}
function idempotencyKey() {
  if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID()
  return 'j6-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2)
}

let loadedContext = ''
async function loadOverview() {
  const supplier = props.supplierId
  const period = props.periodId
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
  clearError()
  stale.value = false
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
    if (supplier !== props.supplierId || period !== props.periodId) return
    const [firstHistory, mine] = await Promise.all([
      nonprofitTaxJ6Api.history(supplier, period, null, PAGE_LIMIT),
      props.canManage ? nonprofitTaxJ6Api.currentDraft(supplier, period, summary.source.input_hash) : Promise.resolve(null),
    ])
    if (supplier !== props.supplierId || period !== props.periodId) return
    current.value = summary.source
    latest.value = summary.latest
    history.value = firstHistory
    legalProfile.value = mine?.legal_profile ?? null
    legalKnown.value = !!mine
    noDraftActions.value = mine?.actions ?? null
    if (mine?.draft && mine.capabilities) {
      // Schéma rozhodnutí patří k obálce: bez něj by editor rozhodnutí u navázaného konceptu nenabídl tituly.
      adopt({ draft: mine.draft, capabilities: mine.capabilities, legal_profile: mine.legal_profile, decision_schema: mine.decision_schema ?? null })
      // Metodu nastavit před poli postavení: zamčený výběr z ní odvozuje cíl resetu.
      manualMethod.value = !!mine.draft.header.method
      methodBasis.value = mine.draft.header.method?.legal_basis ?? ''
      methodEvidence.value = mine.draft.header.method?.evidence ?? ''
      syncProfileFields()
    } else {
      syncProfileFields()
    }
  } catch (value) { report(value) }
  finally { loading.value = false }
}
const headConfirmedId = computed(() => history.value.head.status === 'confirmed' ? history.value.head.assessment_id : null)
async function openDraft() {
  if (!profileValid.value || busy.value) return
  busy.value = true
  clearError()
  try {
    adopt(await nonprofitTaxJ6Api.openDraft(props.supplierId, props.periodId, requestBody()))
    syncProfileFields()
    active.value = 'source'
  } catch (value) { report(value) }
  finally { busy.value = false }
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
  busy.value = true
  clearError()
  try {
    adopt(await nonprofitTaxJ6Api.resetDraft(props.supplierId, props.periodId, draft.value.id, {
      expected_revision: draft.value.revision_no,
      ...requestBody(),
    }))
    syncProfileFields()
  } catch (value) { report(value) }
  finally {
    busy.value = false
    resetAsk.value = false
  }
}
/** Obnovený koncept nebo vyřízené návrhy přenosu: nový stav konceptu a jeho podklady. */
async function adoptChanged(next: J6DraftEnvelope) {
  clearError()
  // Panel obnovy i seznam návrhů se tím odpojí dřív, než by ohlásily konec požadavku.
  busy.value = false
  restoreOpen.value = false
  adopt(next)
  syncProfileFields()
}
/** Tělo obnovy: postavení z formuláře jen bez potvrzeného profilu, metoda z formuláře. */
function restoreBody(): J6DraftOpenRequest {
  return requestBody()
}
/** Připne aktuální revizi právního profilu se stejným postavením; rozhodnutí konceptu zůstanou. */
async function pinLegalProfile() {
  if (!draft.value || !canPinLegalProfile.value || busy.value) return
  busy.value = true
  clearError()
  try {
    adopt(await nonprofitTaxJ6Api.pinLegalProfile(props.supplierId, props.periodId, draft.value.id, {
      expected_revision: draft.value.revision_no,
    }))
    syncProfileFields()
  } catch (value) { report(value) }
  finally { busy.value = false }
}
function sourceLoaded(views: J6SourceView[]) {
  sourceViewList.value = views
}
/** Popis řádku podkladu pro rozhodnutí: doklad a popis, bez načteného kontextu jen číslo řádku deníku. */
function sourceLabel(id: string): string {
  const view = editorTarget.value?.view?.row.id === id ? editorTarget.value.view : sourceViewList.value.find(candidate => candidate.row.id === id) ?? null
  if (view) return [view.entry?.document_no || view.row.account_code, view.entry?.description, dateLabel(locale.value, view.row.date)].filter(Boolean).join(' · ')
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
  busy.value = value
  if (!value && overviewPending) {
    overviewPending = false
    void loadOverview()
  }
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
  if (groupRunning.value && tab !== active.value) return
  active.value = tab
  collectionCursor.value = null
  collectionBack.value = []
  if (!draft.value || tab !== 'decisions') return
  await loadCollection(tab, null)
}
async function loadCollection(tab: Tab, cursor: string | null) {
  if (!draft.value) return
  try {
    if (tab === 'decisions') {
      const page = await nonprofitTaxJ6Api.decisions(props.supplierId, props.periodId, draft.value.id, cursor, PAGE_LIMIT)
      decisions.value = page.rows; collectionAfter.value = page.after
      decisionLines.value = contextMap(page.lines)
    }
    collectionCursor.value = cursor
  } catch (value) { report(value) }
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
  editorTarget.value = { source_id: view.row.id, payload: view.decision ?? null, view }
}
/** Uložené rozhodnutí: převzít koncept, zavřít editor a obnovit seznam, ze kterého se otevřel. */
async function decisionSaved(next: J6DraftEnvelope) {
  clearError()
  // Podklady zůstanou na stejné stránce: řádky snímku se uložením nemění, tabulka znovu načte stránku týmž kurzorem.
  const table = active.value === 'source' ? sourceTable.value : null
  // Seznam rozhodnutí zůstane na stejné stránce i s historií listování: kurzor je keyset podle řádku podkladu
  // a server ho neváže na revizi konceptu, takže platí i po uložení.
  const cursor = collectionCursor.value
  const back = [...collectionBack.value]
  adopt(next, !!table)
  editorTarget.value = null
  toast.success(t('nonprofitTaxJ6.decisionSaved'))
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
    findings?.ensureSummary()
    return focusTarget(findings?.$el as HTMLElement | undefined)
  }
  if (block === 'proposals') return focusTarget(proposalsPanel.value?.$el as HTMLElement | undefined)
  // Schéma rozhodnutí plyne z postavení v hlavičce konceptu: zvolené postavení převezme až obnova konceptu.
  if (block === 'noSchema') return canRestore.value && profileValid.value ? openRestore() : focusTarget(profileSelect.value)
}
/** @returns true, když změna proběhla */
async function mutate(run: () => Promise<J6DraftEnvelope>, reload: Tab): Promise<boolean> {
  if (!draft.value || busy.value) return false
  busy.value = true
  clearError()
  try {
    adopt(await run())
    active.value = reload
    await loadCollection(reload, null)
    return true
  } catch (value) { report(value); return false }
  finally { busy.value = false }
}
function deleteDecision(sourceId: string) {
  if (!draft.value) return
  const body = { expected_revision: draft.value.revision_no, upserts: [], deletes: [{ source_id: sourceId }] }
  void mutate(() => nonprofitTaxJ6Api.patchDecisions(props.supplierId, props.periodId, draft.value!.id, body), 'decisions')
}
async function createPreview() {
  if (!draft.value || busy.value) return
  busy.value = true
  clearError()
  try {
    preview.value = await nonprofitTaxJ6Api.preview(props.supplierId, props.periodId, draft.value.id, draft.value.revision_no)
    previewKind.value = 'result'
    previewPageNo.value = 0
    await loadPreviewPage()
    active.value = 'preview'
  } catch (value) { report(value) }
  finally { busy.value = false }
}
function selectPreviewKind(kind: J6PreviewKind) {
  previewKind.value = kind
  previewPageNo.value = 0
  void loadPreviewPage()
}
// Rychlé přepínání záložek nebo stránek náhledu: starší odpověď nesmí přepsat novější.
let previewPageRequest = 0
async function loadPreviewPage() {
  if (!draft.value || !preview.value) return
  const request = ++previewPageRequest
  try {
    const page = await nonprofitTaxJ6Api.previewPage(props.supplierId, props.periodId, draft.value.id,
      preview.value.preview_token, previewKind.value, previewPageNo.value)
    if (request === previewPageRequest) previewPage.value = page
  } catch (value) { if (request === previewPageRequest) report(value) }
}
async function confirmAssessment(retry = false) {
  if (!draft.value || !acknowledged.value || !reason.value.trim() || busy.value) return
  if (!retry || !confirmRetry.value || confirmRetry.value.draftId !== draft.value.id) {
    confirmRetry.value = { draftId: draft.value.id, body: { expected_revision: draft.value.revision_no,
      expected_assessment_id: headConfirmedId.value, reason: reason.value.trim(), idempotency_key: idempotencyKey() } }
  }
  busy.value = true
  clearError()
  try {
    await nonprofitTaxJ6Api.confirm(props.supplierId, props.periodId, confirmRetry.value.draftId, confirmRetry.value.body)
    confirmRetry.value = null
    toast.success(t('nonprofitTaxJ6.toast.confirmed'))
    envelope.value = null
    await loadOverview()
  } catch (value) {
    const status = (value as { response?: { status?: number } })?.response?.status
    if (status && status < 500) confirmRetry.value = null
    report(value)
  } finally { busy.value = false }
}

function money(cents: number | null | undefined) {
  if (typeof cents !== 'number') return '-'
  return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(cents / 100)
}

const actions = computed<ActionItem[]>(() => [
  { key: 'open', label: t('nonprofitTaxJ6.openDraft'), icon: 'plus', tier: 'primary', variant: 'primary',
    show: !draft.value, disabled: !profileValid.value || busy.value || !props.canManage || legalUnavailable.value || !serverAllows('open') || openNeedsSvj.value,
    disabledReason: serverReason('open') ?? (openNeedsSvj.value ? t('nonprofitTaxJ6.restore.needsSvj') : undefined), run: openDraft },
  // Po připraveném náhledu je hlavním krokem Potvrdit ve formuláři pod náhledem (důvod a zaškrtnutí), nový náhled je vedlejší.
  { key: 'preview', label: t('nonprofitTaxJ6.preview'), icon: 'eye', tier: preview.value ? 'secondary' : 'primary', variant: 'primary',
    show: !!draft.value, disabled: !capabilities.value?.can_preview || sourceStale.value || stale.value || busy.value || legalState.value === 'conflict' || legalUnavailable.value,
    disabledReason: serverReason('preview'), run: createPreview },
  { key: 'restore', label: t('nonprofitTaxJ6.restore.open'), icon: 'uturn', tier: restoreRecommended.value ? 'secondary' : 'overflow', variant: 'warning',
    show: !!draft.value && props.canManage, disabled: !canRestore.value || !profileValid.value, disabledReason: restoreReason.value,
    run: () => { restoreOpen.value = true } },
  { key: 'reset', label: t('nonprofitTaxJ6.resetDraft'), icon: 'trash', tier: 'overflow', variant: 'danger',
    show: !!draft.value && props.canManage, disabled: !editable.value || busy.value || !profileValid.value || !resetFixesConflict.value || legalUnavailable.value || !serverAllows('reset'),
    disabledReason: serverReason('reset') ?? (editable.value && !resetFixesConflict.value ? t('nonprofitTaxJ6.restore.needsSvj') : undefined), run: askReset },
  { key: 'refresh', label: t('nonprofitTaxJ6.reload'), icon: 'cycle', tier: 'secondary', run: loadOverview },
])

watch(manualMethod, () => {
  // Bez konceptu nebo se zamčeným profilem ukáže výběr, co převezme založení nebo reset s ruční metodou.
  if (!draft.value || profileLocked.value) syncProfileFields()
})
watch(() => props.reloadKey, () => {
  if (groupRunning.value) overviewPending = true
  else void loadOverview()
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
    <J6JointChangeNotice v-if="error && jointChange" :joint="jointChange" />
    <p v-if="stale" class="rounded-lg border border-warning-300 bg-warning-50 p-4 text-warning-800">{{ t('nonprofitTaxJ6.stale') }}</p>
    <p v-if="rulesChanged && !stale" data-test="rules-changed" class="rounded-lg border border-warning-300 bg-warning-50 p-4 text-warning-800">{{ t('nonprofitTaxJ6.rulesChanged') }}</p>

    <section v-if="current" class="rounded-lg border border-neutral-200 bg-surface p-4 space-y-4">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-lg font-semibold">{{ t('nonprofitTaxJ6.currentSource') }}</h2>
          <p class="text-sm text-neutral-600">{{ dateLabel(lang, current.header.period.starts_on) }} – {{ dateLabel(lang, current.header.period.ends_on) }} · {{ current.header.ruleset }}</p>
        </div>
        <div class="flex flex-wrap gap-2 text-sm">
          <span class="rounded-full bg-neutral-100 px-3 py-1">{{ t('nonprofitTaxJ6.rows', { count: current.row_count }) }}</span>
          <span class="rounded-full bg-neutral-100 px-3 py-1">{{ t('nonprofitTaxJ6.findings', { count: current.finding_count }) }}</span>
        </div>
      </div>
      <p v-if="latest" data-test="latest" class="text-sm">
        {{ t('nonprofitTaxJ6.latestRevision', { revision: latest.revision_no }) }} · {{ t('nonprofitTaxJ6.status.' + latest.status) }}
        <template v-if="latest.summary"> · {{ t('nonprofitTaxJ6.assessedResult') }}: <span class="font-mono">{{ money(latest.summary.assessed_result_cents) }}</span></template>
        <template v-if="latest.conversion_required"> · {{ t('nonprofitTaxJ6.conversionRequired') }}</template>
        <template v-if="latest.legal_profile"> · <span data-test="latest-legal-profile">{{ t('nonprofitTaxJ6.legalProfile.latest', { revision: latest.legal_profile.revision_no }) }}</span></template>
      </p>
      <J6SourceFindings v-if="current.finding_count > 0" ref="findingsPanel" :key="current.input_hash" :current-hash="current.input_hash" :supplier-id="props.supplierId" :period-id="props.periodId" :autoload="props.showFindings" :bulk="props.showBulk" />
      <div v-if="props.canManage" data-test="legal-profile-status" role="status"
        :class="['rounded-lg border p-3 text-sm', legalState === 'conflict' ? 'border-warning-300 bg-warning-50 text-warning-800' : 'border-neutral-200 bg-neutral-50 text-neutral-700']">
        <template v-if="legalState === 'conflict'">
          <p class="font-medium">{{ t('nonprofitTaxJ6.legalProfile.conflictTitle') }}</p>
          <p v-if="svjModuleConflict" class="mt-1">{{ t('nonprofitTaxJ6.legalProfile.svjModule', { draft: draftPostureLabel }) }}</p>
          <p v-else class="mt-1">{{ t('nonprofitTaxJ6.legalProfile.conflict', { draft: draftPostureLabel, profile: t('nonprofitTaxJ6.profiles.' + (legalProfile?.current?.kind ?? 'documented')) }) }}</p>
        </template>
        <p v-else-if="legalState === 'pinned_same_kind_outdated'">{{ t('nonprofitTaxJ6.legalProfile.outdated', { pinned: legalProfile?.pinned?.revision_no ?? 0, current: legalProfile?.current?.revision_no ?? 0 }) }}</p>
        <p v-else-if="legalState === 'unavailable' || legalProfile?.error" data-test="legal-profile-error">{{ t('nonprofitTaxJ6.legalProfile.unavailable', { message: legalUnavailableReason }) }}</p>
        <p v-else-if="legalState === 'manual' && legalProfile?.current && legalProfile.pinnable">{{ t('nonprofitTaxJ6.legalProfile.unpinned', { current: legalProfile.current.revision_no }) }}</p>
        <p v-else-if="profileLocked">{{ t('nonprofitTaxJ6.legalProfile.adopted', { revision: lockedRevision }) }}</p>
        <p v-else>{{ t('nonprofitTaxJ6.legalProfile.none') }}</p>
        <div class="mt-2 flex flex-wrap items-center gap-3">
          <button v-if="legalState === 'conflict'" type="button" data-test="legal-profile-restore" :class="btnOutline('warning')" class="whitespace-nowrap" :disabled="!canRestore || !profileValid" @click="restoreOpen = true">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.uturn" /></svg>{{ t('nonprofitTaxJ6.restore.open') }}
          </button>
          <button v-if="canPinLegalProfile" type="button" data-test="legal-profile-pin" :class="btnOutline('success')" class="whitespace-nowrap" :disabled="busy || !serverAllows('pin')" @click="pinLegalProfile">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.legalProfile.pin') }}
          </button>
          <RouterLink :to="{ name: 'accounting-nonprofit-dppo', query: { period: String(props.periodId) } }" data-test="legal-profile-link" class="whitespace-nowrap text-xs font-medium text-primary-600 hover:underline">
            {{ profileLocked ? t('nonprofitTaxJ6.legalProfile.open') : t('nonprofitTaxJ6.legalProfile.confirm') }} →
          </RouterLink>
        </div>
        <p v-if="canPinLegalProfile && serverReason('pin')" data-test="legal-profile-pin-reason" class="mt-1 text-xs">{{ serverReason('pin') }}</p>
        <p v-if="legalState === 'conflict' && restoreReason" data-test="legal-profile-restore-reason" class="mt-1 text-xs">{{ restoreReason }}</p>
      </div>
      <div v-if="props.canManage && draft && sourceStale" data-test="source-stale" role="status" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">
        <p>{{ t('nonprofitTaxJ6.restore.staleSources') }}</p>
        <button type="button" data-test="source-stale-restore" class="mt-2 whitespace-nowrap" :class="btnOutline('warning')" :disabled="!canRestore || !profileValid" @click="restoreOpen = true">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.uturn" /></svg>{{ t('nonprofitTaxJ6.restore.open') }}
        </button>
        <p v-if="serverReason('restore')" data-test="source-stale-reason" class="mt-1 text-xs">{{ serverReason('restore') }}</p>
      </div>
      <J6DraftRestorePanel v-if="props.canManage && draft && restoreOpen" ref="restorePanel" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="draft"
        :body="restoreBody" :disabled="!canRestore || !profileValid" @restored="adoptChanged" @close="restoreOpen = false; busy = false"
        @failed="report" @busy="(value: boolean) => { busy = value }" />
      <J6CarryProposals v-if="props.canManage && draft && pendingProposals > 0" ref="proposalsPanel" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="draft"
        :count="pendingProposals" :disabled="!editable || busy || !serverAllows('resolve')" :disabled-reason="serverReason('resolve')" @resolved="adoptChanged" @failed="report"
        @busy="(value: boolean) => { busy = value }" />
      <div class="grid gap-3 md:grid-cols-2">
        <label :class="formLabel">{{ t('nonprofitTaxJ6.profile') }}
          <select ref="profileSelect" v-model="profileKind" data-test="profile-kind" :class="formInput" class="mt-1" :disabled="profileLocked || (!!draft && !editable)">
            <option value="">{{ t('nonprofitTaxJ6.choose') }}</option>
            <option v-for="kind in ['narrow_vpp','broad_vpp','non_vpp','svj','documented']" :key="kind" :value="kind">{{ t('nonprofitTaxJ6.profiles.' + kind) }}</option>
          </select>
        </label>
        <label v-if="profileKind === 'documented'" class="text-sm">{{ t('nonprofitTaxJ6.entityKind') }}
          <input v-if="profileLocked" :value="entityKindLabel" data-test="entity-kind" :class="formInput" class="mt-1" disabled />
          <select v-else v-model="entityKind" data-test="entity-kind" :class="formInput" class="mt-1">
            <option value="">{{ t('nonprofitTaxJ6.choose') }}</option>
            <option v-for="kind in ['narrow_vpp','broad_vpp','non_vpp','svj']" :key="kind" :value="kind">{{ t('nonprofitTaxJ6.profiles.' + kind) }}</option>
          </select>
        </label>
        <label :class="formLabel" class="md:col-span-2">{{ t('nonprofitTaxJ6.profileEvidence') }}
          <textarea v-model="profileEvidence" data-test="profile-evidence" rows="2" maxlength="2000" :class="formTextarea" class="mt-1"
            :disabled="profileLocked" :placeholder="profileLocked && !profileEvidence ? t('nonprofitTaxJ6.legalProfile.evidenceFromProfile') : undefined" />
        </label>
        <label class="inline-flex items-center gap-2 text-sm text-neutral-700 md:col-span-2">
          <ToggleSwitch v-model="manualMethod" data-test="manual-method" :label="t('nonprofitTaxJ6.manualMethod')" />{{ t('nonprofitTaxJ6.manualMethod') }}
        </label>
        <template v-if="manualMethod">
          <label :class="formLabel">{{ t('nonprofitTaxJ6.methodBasis') }}<textarea v-model="methodBasis" rows="2" maxlength="2000" :class="formTextarea" class="mt-1" /></label>
          <label :class="formLabel">{{ t('nonprofitTaxJ6.methodEvidence') }}<textarea v-model="methodEvidence" rows="2" maxlength="2000" :class="formTextarea" class="mt-1" /></label>
        </template>
      </div>
    </section>

    <template v-if="draft">
      <section class="rounded-lg border border-neutral-200 bg-surface p-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div><h2 class="font-semibold">{{ t('nonprofitTaxJ6.draft', { id: draft.id }) }}</h2><p class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.revision', { revision: draft.revision_no }) }}</p></div>
          <span :class="capabilities?.source_complete ? 'text-success-700' : 'text-warning-700'">{{ capabilities?.source_complete ? t('nonprofitTaxJ6.sourceComplete') : t('nonprofitTaxJ6.sourceIncomplete') }}</span>
        </div>
      </section>
      <div role="tablist" class="flex gap-1 overflow-x-auto border-b border-neutral-200" :aria-label="t('nonprofitTaxJ6.sections')">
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
        :capabilities="capabilities" :schema="envelope?.decision_schema ?? null" :editable="editable" :busy="busy" :reload-token="sourceKey"
        :resolvable="groupResolvable" :restore-disabled="!canRestore || !profileValid" :restore-reason="restoreReason"
        @changed="adoptGroups" @failed="report" @running="groupRunningChanged" @show-rows="showGroupRows" @resolve="resolveGroupBlock" />
      <J6SourceTable v-else-if="active === 'source' && !stale" v-bind="sourceTabs.panel('rows')" ref="sourceTable" :key="sourceKey" :supplier-id="props.supplierId" :period-id="props.periodId" :draft-id="draft.id"
        :as-of="periodEnd" :editable="editable" @assess="assessSource" @rows="sourceLoaded" @failed="report" />

      <section v-else-if="active === 'decisions'" class="space-y-4">
        <EmptyState v-if="!decisions.length && !collectionBack.length" data-test="decisions-empty" icon="clipboardCheck" :title="t('nonprofitTaxJ6.noDecisions')" :message="t('nonprofitTaxJ6.noDecisionsHint')" dense boxed />
        <article v-for="row in decisions" :key="row.source_id" data-test="decision-row" class="rounded-lg border border-neutral-200 bg-surface p-4">
          <div class="flex flex-wrap items-start justify-between gap-2"><div><strong>{{ sourceLabel(row.source_id) }}</strong><p class="text-sm">{{ [titleLabel(t, te, row.payload.title), regimeLabel(t, te, row.payload.final_regime)].filter(Boolean).join(" · ") }}</p><p class="text-sm text-neutral-600">{{ row.payload.evidence }}</p></div><div class="flex flex-wrap gap-2"><button type="button" :class="btnOutline('neutral')" @click="editDecision(row)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.edit" /></svg>{{ t('nonprofitTaxJ6.edit') }}</button><button type="button" :class="btnOutline('danger')" :disabled="!editable" @click="deleteDecision(row.source_id)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.trash" /></svg>{{ t('nonprofitTaxJ6.remove') }}</button></div></div>
        </article>
        <div class="flex flex-wrap gap-2"><button type="button" data-test="decisions-previous" :class="btnOutline('neutral')" :disabled="!collectionBack.length" @click="collectionPrevious"><svg class="h-4 w-4 shrink-0 rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.previous') }}</button><button type="button" data-test="decisions-next" :class="btnOutline('neutral')" :disabled="!collectionAfter" @click="collectionNext"><svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}</button></div>
      </section>

      <J6ActivitiesPanel v-else-if="active === 'activities'" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="draft" :editable="editable" :busy="busy"
        @changed="adoptPanel" @failed="report" @busy="(value: boolean) => { busy = value }" />
      <J6FundingPanel v-else-if="active === 'pools' || active === 'links'" :key="active" :as-of="periodEnd" :section="active" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="draft"
        :editable="editable" :busy="busy" @changed="adoptPanel" @failed="report" @busy="(value: boolean) => { busy = value }" />

      <section v-else-if="active === 'preview'" class="space-y-4">
        <p v-if="!preview" class="rounded-lg border border-neutral-200 bg-surface p-4 text-sm text-neutral-600">{{ t('nonprofitTaxJ6.noPreview') }}</p>
        <template v-else>
          <div class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-4">
            <h2 class="font-semibold">{{ t('nonprofitTaxJ6.previewSummary') }}</h2>
            <J6PreviewTables :kind="previewKind" :rows="[]" :summary="preview.summary" summary-only />
          </div>
          <div role="tablist" class="flex gap-1 overflow-x-auto border-b border-neutral-200" :aria-label="t('nonprofitTaxJ6.previewSections')">
            <button v-for="kind in PREVIEW_KINDS" :key="kind" type="button" v-bind="previewTabs.tab(kind)" :data-test="'preview-kind-' + kind"
              class="inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap border-b-2 px-4 py-2 text-sm transition" :class="tabClass(previewKind === kind)" @click="selectPreviewKind(kind)" @keydown="previewTabs.onKeydown">{{ t('nonprofitTaxJ6.previewKinds.' + kind) }}</button>
          </div>
          <div v-bind="previewTabs.panel(previewKind)" class="space-y-4">
          <J6PreviewTables :kind="previewKind" :rows="previewPage?.rows ?? []" :activity-kinds="activityKinds" :lines="contextMap(previewPage?.lines)" :assessments="contextMap(previewPage?.assessments)" />
          <div class="flex flex-wrap gap-2"><button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="previewPageNo === 0" @click="previewPageNo--; loadPreviewPage()"><svg class="h-4 w-4 shrink-0 rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.previous') }}</button><button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="previewPage?.next_page == null" @click="previewPageNo = previewPage?.next_page ?? previewPageNo; loadPreviewPage()"><svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}</button></div>
          </div>
          <div v-if="props.canManage" class="rounded-lg border border-neutral-200 bg-surface p-4 space-y-3"><p class="text-sm text-warning-700">{{ t('nonprofitTaxJ6.freshConfirm') }}</p><label :class="formLabel">{{ t('nonprofitTaxJ6.reason') }}<textarea v-model="reason" data-test="confirm-reason" rows="2" maxlength="2000" :class="formTextarea" class="mt-1" /></label><label class="flex items-start gap-2 text-sm"><input v-model="acknowledged" data-test="confirm-ack" type="checkbox" class="mt-1" /><span>{{ t('nonprofitTaxJ6.acknowledge') }}</span></label><div class="flex flex-wrap gap-2"><button type="button" data-test="confirm" class="whitespace-nowrap" :class="btnFilled('success')" :disabled="!reason.trim() || !acknowledged || busy || sourceStale || !serverAllows('confirm')" @click="confirmAssessment(false)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.confirm') }}</button><button v-if="confirmRetry" type="button" data-test="confirm-retry" class="whitespace-nowrap" :class="btnOutline('warning')" @click="confirmAssessment(true)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitTaxJ6.retryExact') }}</button></div></div>
        </template>
      </section>
      </div>
    </template>

    <div v-if="active === 'history' || !draft" v-bind="draft ? mainTabs.panel('history') : {}">
    <J6HistoryPanel :key="historyKey" :supplier-id="props.supplierId" :period-id="props.periodId"
      :history="history" :can-manage="props.canManage" :busy="busy" :as-of="periodEnd"
      @update:history="value => { history = value }" @notice="historyNotice" @started="clearError" @changed="loadOverview" @failed="report" />
    </div>

    <p v-if="loading" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.loading') }}</p>
    <J6DecisionEditor v-if="draft && editorTarget" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="draft"
      :schema="envelope?.decision_schema ?? null" :editable="editable" :busy="busy" :target="editorTarget" :error="error" :error-field="errorField" :error-code="errorCode" :can-restore="canRestore && profileValid" @restore="restoreFromEditor"
      @saved="decisionSaved" @failed="report" @busy="(value: boolean) => { busy = value }" @close="editorTarget = null" />
    <ConfirmDialog v-if="resetAsk" data-test="reset-dialog" :title="t('nonprofitTaxJ6.resetTitle')" :message="t('nonprofitTaxJ6.resetWarning')"
      :confirm-label="t('nonprofitTaxJ6.resetDraft')" variant="danger" :busy="busy" @confirm="resetDraft" @cancel="resetAsk = false" />
  </div>
</template>
