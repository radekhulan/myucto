<script setup lang="ts">
import { computed, onMounted, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { DimensionValue } from '@/api/dimensions'
import type {
  J6AssessmentHistoryPage, J6AssessmentSummary, J6CurrentSourceHeader, J6DecisionRow, J6LineContext, J6DocumentFormat, J6DraftEnvelope,
  J6DraftOpenRequest, J6LegalProfileStatus, J6PreviewKind,
  J6PreviewPage, J6PreviewReceipt, J6ProfileKind, J6SourceRow, J6TaxDecision, J6CurrentDraft, J6DraftAction,
} from '@/api/nonprofitTaxJ6Types'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formInput, formTextarea, formLabel } from '@/components/ui/formStyles'
import { centsText, parseCents } from '@/utils/nonprofitTaxDraft'
import J6ActivitiesPanel from './J6ActivitiesPanel.vue'
import J6AssessmentEvidence from './J6AssessmentEvidence.vue'
import J6CarryProposals from './J6CarryProposals.vue'
import J6DraftRestorePanel from './J6DraftRestorePanel.vue'
import J6FundingPanel from './J6FundingPanel.vue'
import J6PreviewTables from './J6PreviewTables.vue'
import J6ReceiptPicker from './J6ReceiptPicker.vue'
import J6SourceFindings from './J6SourceFindings.vue'
import J6SourceTable from './J6SourceTable.vue'
import { mergeJ6Envelope } from './j6Envelope'
import { dateLabel, journalLineLabel, loadActivityKinds, methodLabel, regimeLabel, titleLabel } from './j6Labels'
import { contextMap, sourceViews, type J6SourceView } from './j6SourceView'

const props = defineProps<{ supplierId: number; periodId: number; canManage: boolean; reloadKey: number; showFindings?: boolean; showBulk?: boolean }>()
const { t, te, locale } = useI18n()
const lang = computed(() => locale.value)
const PAGE_LIMIT = 100
const PREVIEW_KINDS: J6PreviewKind[] = ['result', 'activity', 'decision', 'coverage', 'usage', 'funding_reference', 'funding_history']
const TABS = ['source', 'decisions', 'activities', 'pools', 'links', 'preview', 'history'] as const
const expenseTitles = ['cost', 'nonbusiness_cost', 'excluded_cost', 'withholding_interest_cost']
type Tab = 'source' | 'decisions' | 'activities' | 'pools' | 'links' | 'preview' | 'history'
type DecisionFact = { key: string; type: 'string' | 'number' | 'boolean'; value: string }

const loading = ref(false)
const busy = ref(false)
const error = ref('')
const stale = ref(false)
const current = ref<J6CurrentSourceHeader | null>(null)
const envelope = ref<J6DraftEnvelope | null>(null)
const history = ref<J6AssessmentHistoryPage>({ head: { assessment_id: null, revision_no: 0, status: null }, rows: [], after: null })
const latest = ref<J6AssessmentSummary | null>(null)
const historyAction = ref<{ kind: 'withdraw' | 'convert'; row: J6AssessmentSummary; key: string } | null>(null)
const historyReason = ref('')
const historyAcknowledged = ref(false)
const historyCursor = ref<string | null>(null)
const historyBack = ref<(string | null)[]>([])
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
const sourceRows = ref<J6SourceRow[]>([])
const sourceViewList = ref<J6SourceView[]>([])
/** Změna klíče tabulku podkladů znovu připojí: nová stránka od začátku se stejným filtrem z URL. */
const sourceKey = ref(0)
const decisions = ref<J6DecisionRow[]>([])
/** Doklad a popis řádků seznamu rozhodnutí podle současného deníku (ze stránky rozhodnutí). */
const decisionLines = ref<Record<string, J6LineContext>>({})
const collectionAfter = ref<string | null>(null)
const collectionCursor = ref<string | null>(null)
const collectionBack = ref<(string | null)[]>([])

const decision = ref<{ source_id: string; payload: J6TaxDecision }>({
  source_id: '',
  payload: { title: '', evidence: '', final_regime: '', final_method: '' },
})
const decisionFacts = ref<DecisionFact[]>([])
/** Odkaz zúčtování daru z fondu na řádek přijetí (`facts.receipt`); vnořený objekt mimo obecná fakta. */
const receiptLine = ref('')
const receiptEvidence = ref('')
/** Výsledek ročního testu činnosti v roce přijetí neosvobozeného daru (úzký VPP); prázdné = přičten (zdanitelný). */
const receiptRegime = ref<'' | 'subject' | 'out_of_scope'>('')
const decisionSource = ref<J6SourceRow | null>(null)
/** Řádek podkladu s kontextem dokladu, ke kterému se rozhodnutí píše (popis místo identifikátoru). */
const decisionView = ref<J6SourceView | null>(null)
/** Řádek rozhodnutí se hledal ve snímku konceptu a není v něm. */
const decisionSourceMissing = ref(false)
const deductibleAmount = ref('')
const deductibleError = ref('')
const deductibleErrorId = useId()

const activityKinds = ref<DimensionValue[]>([])
const preview = ref<J6PreviewReceipt | null>(null)
const previewKind = ref<J6PreviewKind>('result')
const previewPage = ref<J6PreviewPage | null>(null)
const previewPageNo = ref(0)
const reason = ref('')
const acknowledged = ref(false)
const confirmRetry = ref<{ draftId: number; body: { expected_revision: number; expected_assessment_id: number | null; reason: string; idempotency_key: string } } | null>(null)
const selectedAssessment = ref<number | null>(null)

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
/** Záložky stejným stylem jako sousední obrazovky (podtržená aktivní záložka). */
function tabClass(selected: boolean): string {
  return selected ? 'border-primary-600 font-medium text-primary-700' : 'border-transparent text-neutral-600 hover:text-neutral-800'
}
const capabilities = computed(() => envelope.value?.capabilities ?? null)
const rulesChanged = computed(() => capabilities.value?.reason_code === 'nonprofit_tax_draft_rules_changed')
const editable = computed(() => props.canManage && !!capabilities.value?.can_edit && !stale.value)
const decisionSourceRow = computed(() => {
  const id = decision.value.source_id
  return decisionSource.value?.id === id ? decisionSource.value : sourceRows.value.find(row => row.id === id)
})
/**
 * Storno ručního zúčtování daru na majetek z dřívějšího roku: výsledek ročního testu se uvádí za rok stornovaného
 * zúčtování (u daru mimo majetek dál za rok přijetí) a volba „zdaněno“ se posílá výslovně.
 */
const reversalRow = computed(() => {
  const release = decisionSourceRow.value?.fund_release
  const flag = (key: string, value: 'true' | 'false') => decisionFacts.value.some(fact => fact.key.trim() === key && fact.type === 'boolean' && fact.value === value)
  return release?.mode === 'manual' && release.prior_period_reversal === true && flag('asset_purpose', 'true') && flag('claim_exemption', 'false')
})
const isExpenseDecision = computed(() => decisionSourceRow.value
  ? decisionSourceRow.value.kind === 'expense'
  : expenseTitles.includes(decision.value.payload.title.trim()))
/** Konečné způsoby zdanění při ruční metodě: přijetí na fond má vlastní; bez načteného zdroje se nabídnou všechny. */
const finalMethods = computed(() => {
  const kind = decisionSourceRow.value?.kind
  if (kind === 'receipt') return ['none', 'unbooked_addition', 'deferred']
  if (kind === 'fund_decrease') return ['none']
  if (kind) return ['return', 'none', 'final_withholding']
  return ['return', 'none', 'final_withholding', 'unbooked_addition', 'deferred']
})
const deductibleIsFixedZero = computed(() => isExpenseDecision.value
  && (decisionSourceRow.value?.mandatory_non_deductible || decision.value.payload.title.trim() === 'excluded_cost'))
watch([deductibleAmount, decisionSourceRow, () => decision.value.source_id, () => decision.value.payload.title], () => {
  deductibleError.value = ''
})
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
function report(value: unknown) {
  const code = codeOf(value)
  if (code === 'nonprofit_tax_cursor_stale' || code === 'nonprofit_tax_draft_changed' || code === 'nonprofit_tax_assessment_changed') {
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
  const translated = code && knownErrors.has(code) ? t('nonprofitTaxJ6.errors.' + code) : undefined
  // Hláška zámku daru může vypsat období, která je nutné nejdřív odvolat; bez ní by uživatel nevěděl, jak dál.
  // Hlášku bez seznamu období nahradí překlad.
  const listsPeriods = code === 'nonprofit_tax_gift_election_locked' && /\d{4}-\d{2}-\d{2}/.test(apiErrorMessage(value, ''))
  const message = code === 'nonprofit_tax_facts_incomplete' || listsPeriods
    ? apiErrorMessage(value, translated) : translated ?? apiErrorMessage(value)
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
function invalidatePages() {
  sourceRows.value = []
  sourceKey.value++
  sourceViewList.value = []
  decisions.value = []
  collectionAfter.value = null
  collectionCursor.value = null
  collectionBack.value = []
  preview.value = null
  previewPage.value = null
  previewPageNo.value = 0
  acknowledged.value = false
}
function adopt(next: J6DraftEnvelope) {
  // Odpověď úpravy nezjišťuje zastarání podkladů ani změnu pravidel; u téhož snímku platí dříve zjištěný stav.
  envelope.value = mergeJ6Envelope(envelope.value, next)
  legalProfile.value = next.legal_profile
  legalKnown.value = true
  stale.value = false
  confirmRetry.value = null
  invalidatePages()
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
  decisionSource.value = null
  decisionView.value = null
  invalidatePages()
  historyCursor.value = null
  historyBack.value = []
  historyAction.value = null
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
      adopt({ draft: mine.draft, capabilities: mine.capabilities, legal_profile: mine.legal_profile })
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
async function resetDraft() {
  if (!draft.value || busy.value || !profileValid.value || !resetFixesConflict.value || legalUnavailable.value
    || !window.confirm(t('nonprofitTaxJ6.resetWarning'))) return
  busy.value = true
  clearError()
  try {
    adopt(await nonprofitTaxJ6Api.resetDraft(props.supplierId, props.periodId, draft.value.id, {
      expected_revision: draft.value.revision_no,
      ...requestBody(),
    }))
    syncProfileFields()
  } catch (value) { report(value) }
  finally { busy.value = false }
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
  sourceRows.value = views.map(view => view.row)
}
/** Popis řádku podkladu pro rozhodnutí: doklad a popis, bez načteného kontextu jen číslo řádku deníku. */
function sourceLabel(id: string): string {
  const view = decisionView.value?.row.id === id ? decisionView.value : null
  if (view) return [view.entry?.document_no || view.row.account_code, view.entry?.description, dateLabel(locale.value, view.row.date)].filter(Boolean).join(' · ')
  return journalLineLabel(t, locale.value, id, decisionLines.value[id])
}
/** Změna konceptu z panelu činností nebo financování: panel zůstane, jen znovu načte svůj seznam. */
function adoptPanel(next: J6DraftEnvelope) {
  clearError()
  adopt(next)
}

async function selectTab(tab: Tab) {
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
let decisionSourceTicket = 0
/**
 * Řádek podkladu rozhodnutí, který není na načtené stránce podkladů: načte ho filtr `source_id` (průchod snímku po dávkách).
 * Bez něj by editor nevěděl o zúčtování fondu, úbytku ani rozsahu uznatelné části.
 */
async function loadDecisionSource(id: string, ticket: number) {
  if (!draft.value) return
  try {
    let after: string | null = null
    do {
      const page = await nonprofitTaxJ6Api.draftSource(props.supplierId, props.periodId, draft.value.id, after, 1, { source_id: id })
      if (ticket !== decisionSourceTicket || decision.value.source_id !== id) return
      const view = sourceViews(page).find(candidate => candidate.row.id === id)
      if (view) {
        decisionSource.value = view.row
        decisionView.value = view
        if (receiptLine.value === '' && view.row.fund_release?.mode === 'capital') receiptLine.value = String(view.row.fund_release.receipt_line_id)
        return
      }
      // Stejný kurzor znovu by znamenal zacyklení; řádek pak považovat za nenalezený.
      after = page.after !== after ? page.after : null
    } while (after)
    decisionSourceMissing.value = true
  } catch (value) { if (ticket === decisionSourceTicket) report(value) }
}
function editDecision(row: J6DecisionRow) {
  decision.value = { source_id: row.source_id, payload: { ...row.payload } }
  deductibleAmount.value = Number.isSafeInteger(row.payload.deductible_cents) ? centsText(row.payload.deductible_cents) : ''
  deductibleError.value = ''
  const { receipt, ...facts } = row.payload.facts ?? {}
  const reference = receipt !== null && typeof receipt === 'object' ? receipt : null
  const ticket = ++decisionSourceTicket
  decisionSourceMissing.value = false
  const view = sourceViewList.value.find(candidate => candidate.row.id === row.source_id) ?? null
  const source = view?.row
  decisionSource.value = source ?? null
  decisionView.value = view
  receiptLine.value = reference?.line_id !== undefined ? String(reference.line_id)
    : source?.fund_release?.mode === 'capital' ? String(source.fund_release.receipt_line_id) : ''
  receiptEvidence.value = reference?.treatment_evidence ?? ''
  receiptRegime.value = reference?.regime ?? ''
  decisionFacts.value = Object.entries(facts).map(([key, value]) => ({
    key,
    type: typeof value === 'boolean' ? 'boolean' : typeof value === 'number' ? 'number' : 'string',
    value: String(value),
  }))
  if (!source) void loadDecisionSource(row.source_id, ticket)
}
function assessSource(view: J6SourceView) {
  // Řádek už rozhodnutí má: otevřít ho k úpravě, ne prázdný formulář, který by uložením přepsal fakta a uznatelnou část.
  if (view.decision) {
    editDecision({ source_id: view.row.id, payload: view.decision, record_hash: '' })
    decisionView.value = view
    void selectTab('decisions')
    return
  }
  const row = view.row
  decisionSourceTicket++
  decisionSourceMissing.value = false
  decisionSource.value = row
  decisionView.value = view
  decision.value = { source_id: row.id, payload: { title: '', evidence: '', final_regime: '', final_method: '' } }
  decisionFacts.value = []
  receiptLine.value = row.fund_release?.mode === 'capital' ? String(row.fund_release.receipt_line_id) : ''
  receiptEvidence.value = ''
  receiptRegime.value = ''
  deductibleAmount.value = ''
  deductibleError.value = ''
  void selectTab('decisions')
}
async function mutate(run: () => Promise<J6DraftEnvelope>, reload: Tab) {
  if (!draft.value || busy.value) return
  busy.value = true
  clearError()
  try {
    adopt(await run())
    active.value = reload
    await loadCollection(reload, null)
  } catch (value) { report(value) }
  finally { busy.value = false }
}
function saveDecision() {
  if (!draft.value || !editable.value || busy.value || !decision.value.source_id || !decision.value.payload.title || !decision.value.payload.evidence.trim()) return
  const payload = { ...decision.value.payload }
  if (isExpenseDecision.value) {
    if (deductibleIsFixedZero.value) {
      payload.deductible_cents = 0
    } else {
      if (!deductibleAmount.value.trim()) {
        deductibleError.value = t('nonprofitTaxJ6.deductibleRequired')
        return
      }
      try {
        payload.deductible_cents = parseCents(deductibleAmount.value)
      } catch {
        deductibleError.value = t('nonprofitTaxJ6.deductibleInvalid')
        return
      }
      const sourceAmount = decisionSourceRow.value?.amount_cents
      if (sourceAmount !== undefined && (Math.abs(payload.deductible_cents) > Math.abs(sourceAmount) || payload.deductible_cents * Math.sign(sourceAmount) < 0)) {
        deductibleError.value = t('nonprofitTaxJ6.deductibleRange')
        return
      }
    }
  }
  payload.facts = Object.fromEntries(decisionFacts.value.filter(fact => fact.key.trim()).map(fact => [
    fact.key.trim(),
    fact.type === 'boolean' ? fact.value === 'true' : fact.type === 'number' ? Number(fact.value) : fact.value,
  ]))
  // Odkaz na řádek fondu nese každé zúčtování fondu (i příděl ze zisku) a úbytek fondu z daru; doložení roku přijetí a test jen dar.
  const gift = payload.title.trim() === 'gift'
  const decrease = decisionSourceRow.value?.kind === 'fund_decrease'
  if ((gift || decrease || decisionSourceRow.value?.fund_release) && (receiptLine.value || receiptEvidence.value.trim())) {
    payload.facts.receipt = {
      ...(receiptLine.value ? { line_id: Number(receiptLine.value) } : {}),
      ...(gift && receiptEvidence.value.trim() ? { treatment_evidence: receiptEvidence.value.trim() } : {}),
      ...(gift && receiptRegime.value ? { regime: receiptRegime.value } : {}),
    }
  }
  const body = { expected_revision: draft.value.revision_no,
    upserts: [{ source_id: decision.value.source_id, payload }], deletes: [] }
  void mutate(() => nonprofitTaxJ6Api.patchDecisions(props.supplierId, props.periodId, draft.value!.id, body), 'decisions')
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
async function loadPreviewPage() {
  if (!draft.value || !preview.value) return
  try {
    previewPage.value = await nonprofitTaxJ6Api.previewPage(props.supplierId, props.periodId, draft.value.id,
      preview.value.preview_token, previewKind.value, previewPageNo.value)
  } catch (value) { report(value) }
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
    envelope.value = null
    await loadOverview()
  } catch (value) {
    const status = (value as { response?: { status?: number } })?.response?.status
    if (status && status < 500) confirmRetry.value = null
    report(value)
  } finally { busy.value = false }
}

async function loadHistory(cursor: string | null) {
  try {
    history.value = await nonprofitTaxJ6Api.history(props.supplierId, props.periodId, cursor, PAGE_LIMIT)
    historyCursor.value = cursor
  } catch (value) {
    if (cursor !== null && codeOf(value) === 'nonprofit_tax_cursor_stale') {
      // Mezitím vznikla nová revize: kurzor patří staré hlavě historie, načteme ji od začátku.
      historyBack.value = []
      // Jen nová hláška: listování historií nemění koncept, obnovený stav profilu dál platí.
      errorGeneration++
      error.value = t('nonprofitTaxJ6.historyChanged')
      await loadHistory(null)
      return
    }
    report(value)
  }
}
const isPaged = (row: J6AssessmentSummary) => row.storage_version === 'paged_v2'
const canWithdraw = (row: J6AssessmentSummary) => props.canManage && isPaged(row) && row.status === 'confirmed'
  && row.id === history.value.head.assessment_id
const canConvert = (row: J6AssessmentSummary) => props.canManage && !isPaged(row) && !!row.source_input_hash
function startHistoryAction(kind: 'withdraw' | 'convert', row: J6AssessmentSummary) {
  historyAction.value = { kind, row, key: idempotencyKey() }
  historyReason.value = ''
  historyAcknowledged.value = false
}
async function runHistoryAction() {
  const action = historyAction.value
  if (!action || busy.value || !historyAcknowledged.value || !historyReason.value.trim()) return
  busy.value = true
  clearError()
  try {
    if (action.kind === 'withdraw') {
      await nonprofitTaxJ6Api.withdraw(props.supplierId, props.periodId, action.row.id,
        { reason: historyReason.value.trim(), idempotency_key: action.key })
    } else {
      await nonprofitTaxJ6Api.convert(props.supplierId, props.periodId, action.row.id, {
        expected_storage_version: action.row.storage_version,
        expected_input_hash: action.row.source_input_hash ?? '', reason: historyReason.value.trim() })
    }
    historyAction.value = null
    await loadOverview()
  } catch (value) { report(value) }
  finally { busy.value = false }
}
function money(cents: number | null | undefined) {
  if (typeof cents !== 'number') return '-'
  return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(cents / 100)
}
function saveBlob(data: Blob, name: string) {
  const url = URL.createObjectURL(data)
  const link = document.createElement('a')
  link.href = url
  link.download = name
  link.click()
  URL.revokeObjectURL(url)
}
async function downloadDocument(id: number, format: J6DocumentFormat) {
  try {
    const response = await nonprofitTaxJ6Api.document(props.supplierId, id, format)
    saveBlob(response.data as Blob, 'danove-posouzeni-' + id + '.' + format)
  } catch (value) { report(value) }
}
async function historyNext() {
  if (!history.value.after) return
  historyBack.value.push(historyCursor.value)
  await loadHistory(history.value.after)
}
async function historyPrevious() {
  const cursor = historyBack.value.pop()
  if (cursor === undefined) return
  await loadHistory(cursor)
}
function openAssessment(id: number) {
  selectedAssessment.value = id
}
async function downloadExport(id: number) {
  try {
    const response = await nonprofitTaxJ6Api.export(props.supplierId, id)
    saveBlob(response.data as Blob, 'danove-posouzeni-' + id + '.ndjson')
  } catch (value) { report(value) }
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
    disabledReason: serverReason('reset') ?? (editable.value && !resetFixesConflict.value ? t('nonprofitTaxJ6.restore.needsSvj') : undefined), run: resetDraft },
  { key: 'refresh', label: t('nonprofitTaxJ6.reload'), icon: 'cycle', tier: 'secondary', run: loadOverview },
])

watch(manualMethod, () => {
  // Bez konceptu nebo se zamčeným profilem ukáže výběr, co převezme založení nebo reset s ruční metodou.
  if (!draft.value || profileLocked.value) syncProfileFields()
})
watch(() => props.reloadKey, () => { void loadOverview() })
// Volba „zdaněno“ storna daru na majetek se po změně faktů (osvobození, jiný účel) nesmí odeslat skrytě.
watch(reversalRow, reversal => { if (!reversal && receiptRegime.value === 'subject') receiptRegime.value = '' })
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
      <J6SourceFindings v-if="current.finding_count > 0" :key="current.input_hash" :current-hash="current.input_hash" :supplier-id="props.supplierId" :period-id="props.periodId" :autoload="props.showFindings" :bulk="props.showBulk" />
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
      <J6DraftRestorePanel v-if="props.canManage && draft && restoreOpen" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="draft"
        :body="restoreBody" :disabled="!canRestore || !profileValid" @restored="adoptChanged" @close="restoreOpen = false; busy = false"
        @failed="report" @busy="(value: boolean) => { busy = value }" />
      <J6CarryProposals v-if="props.canManage && draft && pendingProposals > 0" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="draft"
        :count="pendingProposals" :disabled="!editable || busy || !serverAllows('resolve')" :disabled-reason="serverReason('resolve')" @resolved="adoptChanged" @failed="report"
        @busy="(value: boolean) => { busy = value }" />
      <div class="grid gap-3 md:grid-cols-2">
        <label :class="formLabel">{{ t('nonprofitTaxJ6.profile') }}
          <select v-model="profileKind" data-test="profile-kind" :class="formInput" class="mt-1" :disabled="profileLocked || (!!draft && !editable)">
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
        <label class="flex items-center gap-2 text-sm md:col-span-2"><input v-model="manualMethod" data-test="manual-method" type="checkbox" />{{ t('nonprofitTaxJ6.manualMethod') }}</label>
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
      <nav class="flex overflow-x-auto border-b border-neutral-200" :aria-label="t('nonprofitTaxJ6.sections')">
        <button v-for="tab in TABS" :key="tab" type="button" :data-test="'tab-' + tab" :aria-current="active === tab ? 'page' : undefined"
          class="-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm" :class="tabClass(active === tab)" @click="selectTab(tab)">
          {{ t('nonprofitTaxJ6.tabs.' + tab) }}
        </button>
      </nav>

      <J6SourceTable v-if="active === 'source' && !stale" :key="sourceKey" :supplier-id="props.supplierId" :period-id="props.periodId" :draft-id="draft.id"
        :as-of="periodEnd" :editable="editable" @assess="assessSource" @rows="sourceLoaded" @failed="report" />

      <section v-else-if="active === 'decisions'" class="space-y-4">
        <div class="rounded-lg border border-neutral-200 bg-surface p-4 space-y-3">
          <h2 class="font-semibold">{{ t('nonprofitTaxJ6.decisionEditor') }}</h2>
          <div class="grid gap-3 md:grid-cols-2">
            <div :class="formLabel" class="md:col-span-2">{{ t('nonprofitTaxJ6.decisionSource') }}
              <p data-test="decision-source" class="mt-1 text-sm text-neutral-800">{{ decision.source_id ? sourceLabel(decision.source_id) : t('nonprofitTaxJ6.decisionSourceHint') }}</p>
              <p v-if="decisionSourceMissing" data-test="decision-source-missing" class="mt-1 text-sm text-warning-800">{{ t('nonprofitTaxJ6.decisionSourceMissing') }}</p>
            </div>
            <label :class="formLabel">{{ t('nonprofitTaxJ6.titleField') }}<input v-model="decision.payload.title" data-test="decision-title" :class="formInput" class="mt-1" /></label>
            <label :class="formLabel">{{ t('nonprofitTaxJ6.regime') }}<select v-model="decision.payload.final_regime" :class="formInput" class="mt-1"><option value="">{{ t('nonprofitTaxJ6.choose') }}</option><option v-for="value in ['subject','exempt','out_of_scope']" :key="value" :value="value">{{ regimeLabel(t, te, value) }}</option></select></label>
            <label :class="formLabel">{{ t('nonprofitTaxJ6.finalMethod') }}<select v-model="decision.payload.final_method" :class="formInput" class="mt-1"><option value="">{{ t('nonprofitTaxJ6.choose') }}</option><option v-for="value in finalMethods" :key="value" :value="value">{{ methodLabel(t, te, value) }}</option></select></label>
            <label :class="formLabel">{{ t('nonprofitTaxJ6.legalBasis') }}<input v-model="decision.payload.legal_basis" maxlength="2000" :class="formInput" class="mt-1" /></label>
            <template v-if="decisionSourceRow?.fund_release || decisionSourceRow?.kind === 'fund_decrease' || receiptLine || receiptEvidence">
              <J6ReceiptPicker v-if="draft && (decisionSourceRow?.fund_release || decisionSourceRow?.kind === 'fund_decrease')" v-model="receiptLine"
                :supplier-id="props.supplierId" :period-id="props.periodId" :draft-id="draft.id" :source-id="decision.source_id" :title="decision.payload.title"
                :label="t(decision.payload.title.trim() === 'gift' || !decisionSourceRow?.fund_release ? 'nonprofitTaxJ6.receiptLine' : 'nonprofitTaxJ6.fundLine')"
                :locked="decisionSourceRow?.fund_release?.mode === 'capital' && !decisionSourceRow.fund_release.receipt_carried && receiptLine !== ''"
                :disabled="!editable" @failed="report" />
              <p v-else-if="!decisionSourceRow && !decisionSourceMissing" data-test="receipt-source-loading" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.loading') }}</p>
              <label v-if="decision.payload.title.trim() === 'gift'" :class="formLabel">{{ t(reversalRow ? 'nonprofitTaxJ6.reversedReleaseRegime' : 'nonprofitTaxJ6.receiptRegime') }}<select v-model="receiptRegime" data-test="receipt-regime" :class="formInput" class="mt-1"><option v-if="reversalRow" value="" disabled>{{ t('nonprofitTaxJ6.choose') }}</option><option :value="reversalRow ? 'subject' : ''">{{ t(reversalRow ? 'nonprofitTaxJ6.reversedReleaseRegimeSubject' : 'nonprofitTaxJ6.receiptRegimeSubject') }}</option><option value="out_of_scope">{{ t('nonprofitTaxJ6.receiptRegimeOutOfScope') }}</option></select></label>
              <label v-if="decision.payload.title.trim() === 'gift'" :class="formLabel">{{ t('nonprofitTaxJ6.receiptTreatmentEvidence') }}<textarea v-model="receiptEvidence" rows="2" maxlength="2000" data-test="receipt-evidence" :class="formTextarea" class="mt-1" /></label>
              <p v-if="decisionSourceRow?.kind !== 'fund_decrease'" data-test="receipt-hint" class="text-sm text-neutral-600 md:col-span-2">{{ t('nonprofitTaxJ6.receiptHint') }}</p>
            </template>
            <p v-if="decisionSourceRow?.kind === 'receipt'" class="text-sm text-neutral-600 md:col-span-2">{{ t('nonprofitTaxJ6.fundReceiptHint') }}</p>
            <p v-if="decisionSourceRow?.kind === 'fund_decrease'" data-test="fund-decrease-hint" class="text-sm text-neutral-600 md:col-span-2">{{ t('nonprofitTaxJ6.fundDecreaseHint') }}</p>
            <div v-if="isExpenseDecision">
              <label :class="formLabel">
                {{ t('nonprofitTaxJ6.deductibleBeforeFunding') }}
                <input :value="deductibleIsFixedZero ? '0.00' : deductibleAmount" inputmode="decimal" :class="formInput" class="mt-1"
                  :readonly="deductibleIsFixedZero || !editable" :required="!deductibleIsFixedZero && editable"
                  :aria-invalid="deductibleError ? 'true' : undefined" :aria-describedby="deductibleError ? deductibleErrorId : undefined"
                  @input="deductibleAmount = ($event.target as HTMLInputElement).value" />
              </label>
              <p v-if="deductibleError" :id="deductibleErrorId" role="alert" class="mt-1 text-sm text-danger-700">{{ deductibleError }}</p>
            </div>
            <label :class="formLabel">{{ t('nonprofitTaxJ6.cohort') }}<input v-model="decision.payload.cohort" :class="formInput" class="mt-1" /></label>
            <label :class="formLabel" class="md:col-span-2">{{ t('nonprofitTaxJ6.evidence') }}<textarea v-model="decision.payload.evidence" rows="2" maxlength="2000" :class="formTextarea" class="mt-1" /></label>
          </div>
          <fieldset class="space-y-2">
            <legend class="text-sm font-medium">{{ t('nonprofitTaxJ6.structuredFacts') }}</legend>
            <div v-for="(fact, index) in decisionFacts" :key="index" class="grid gap-2 md:grid-cols-[1fr_10rem_1fr_auto]">
              <input v-model="fact.key" :placeholder="t('nonprofitTaxJ6.factKey')" :class="formInput" />
              <select v-model="fact.type" :class="formInput"><option value="string">string</option><option value="number">number</option><option value="boolean">boolean</option></select>
              <select v-if="fact.type === 'boolean'" v-model="fact.value" :class="formInput"><option value="true">{{ t('nonprofitTaxJ6.yes') }}</option><option value="false">{{ t('nonprofitTaxJ6.no') }}</option></select>
              <input v-else v-model="fact.value" :type="fact.type === 'number' ? 'number' : 'text'" :class="formInput" />
              <button type="button" :class="btnOutline('danger')" @click="decisionFacts.splice(index, 1)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.trash" /></svg>{{ t('nonprofitTaxJ6.remove') }}</button>
            </div>
            <button type="button" :class="btnOutline('neutral')" @click="decisionFacts.push({ key: '', type: 'string', value: '' })"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.plus" /></svg>{{ t('nonprofitTaxJ6.addFact') }}</button>
          </fieldset>
          <button type="button" :class="btnOutline('success')" :disabled="!editable" @click="saveDecision"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.save') }}</button>
        </div>
        <article v-for="row in decisions" :key="row.source_id" data-test="decision-row" class="rounded-lg border border-neutral-200 bg-surface p-4">
          <div class="flex flex-wrap items-start justify-between gap-2"><div><strong>{{ sourceLabel(row.source_id) }}</strong><p class="text-sm">{{ [titleLabel(t, te, row.payload.title), regimeLabel(t, te, row.payload.final_regime)].filter(Boolean).join(" · ") }}</p><p class="text-sm text-neutral-600">{{ row.payload.evidence }}</p></div><div class="flex flex-wrap gap-2"><button type="button" :class="btnOutline('neutral')" @click="editDecision(row)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.edit" /></svg>{{ t('nonprofitTaxJ6.edit') }}</button><button type="button" :class="btnOutline('danger')" :disabled="!editable" @click="deleteDecision(row.source_id)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.trash" /></svg>{{ t('nonprofitTaxJ6.remove') }}</button></div></div>
        </article>
        <div class="flex flex-wrap gap-2"><button type="button" :class="btnOutline('neutral')" :disabled="!collectionBack.length" @click="collectionPrevious"><svg class="h-4 w-4 shrink-0 rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.previous') }}</button><button type="button" :class="btnOutline('neutral')" :disabled="!collectionAfter" @click="collectionNext"><svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}</button></div>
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
          <nav class="flex overflow-x-auto border-b border-neutral-200" :aria-label="t('nonprofitTaxJ6.previewSections')">
            <button v-for="kind in PREVIEW_KINDS" :key="kind" type="button" :data-test="'preview-kind-' + kind" :aria-current="previewKind === kind ? 'page' : undefined"
              class="-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm" :class="tabClass(previewKind === kind)" @click="selectPreviewKind(kind)">{{ t('nonprofitTaxJ6.previewKinds.' + kind) }}</button>
          </nav>
          <J6PreviewTables :kind="previewKind" :rows="previewPage?.rows ?? []" :activity-kinds="activityKinds" :lines="contextMap(previewPage?.lines)" :assessments="contextMap(previewPage?.assessments)" />
          <div class="flex flex-wrap gap-2"><button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="previewPageNo === 0" @click="previewPageNo--; loadPreviewPage()"><svg class="h-4 w-4 shrink-0 rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.previous') }}</button><button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="previewPage?.next_page == null" @click="previewPageNo = previewPage?.next_page ?? previewPageNo; loadPreviewPage()"><svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}</button></div>
          <div v-if="props.canManage" class="rounded-lg border border-neutral-200 bg-surface p-4 space-y-3"><p class="text-sm text-warning-700">{{ t('nonprofitTaxJ6.freshConfirm') }}</p><label :class="formLabel">{{ t('nonprofitTaxJ6.reason') }}<textarea v-model="reason" data-test="confirm-reason" rows="2" maxlength="2000" :class="formTextarea" class="mt-1" /></label><label class="flex items-start gap-2 text-sm"><input v-model="acknowledged" data-test="confirm-ack" type="checkbox" class="mt-1" /><span>{{ t('nonprofitTaxJ6.acknowledge') }}</span></label><div class="flex flex-wrap gap-2"><button type="button" data-test="confirm" class="whitespace-nowrap" :class="btnFilled('success')" :disabled="!reason.trim() || !acknowledged || busy || sourceStale || !serverAllows('confirm')" @click="confirmAssessment(false)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.confirm') }}</button><button v-if="confirmRetry" type="button" data-test="confirm-retry" class="whitespace-nowrap" :class="btnOutline('warning')" @click="confirmAssessment(true)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitTaxJ6.retryExact') }}</button></div></div>
        </template>
      </section>
    </template>

    <section v-if="active === 'history' || !draft" class="space-y-3">
      <h2 class="text-lg font-semibold">{{ t('nonprofitTaxJ6.history') }}</h2>
      <article v-for="row in history.rows" :key="row.id" data-test="history-row" class="rounded-lg border border-neutral-200 bg-surface p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="space-y-1">
            <div class="flex flex-wrap items-center gap-2">
              <strong>{{ t('nonprofitTaxJ6.revision', { revision: row.revision_no }) }}</strong>
              <span :class="row.status === 'confirmed' ? 'rounded-full bg-success-50 px-2 py-0.5 text-xs text-success-700' : 'rounded-full bg-neutral-100 px-2 py-0.5 text-xs text-neutral-700'">{{ t('nonprofitTaxJ6.status.' + row.status) }}</span>
              <span v-if="!isPaged(row)" class="rounded-full bg-warning-50 px-2 py-0.5 text-xs text-warning-800">{{ t('nonprofitTaxJ6.conversionRequired') }}</span>
            </div>
            <p class="text-sm text-neutral-600">{{ row.created_at }} · {{ row.reason }}</p>
            <p v-if="row.summary" class="text-sm">{{ t('nonprofitTaxJ6.assessedResult') }}: <span class="font-mono">{{ money(row.summary.assessed_result_cents) }}</span></p>
          </div>
          <div class="flex flex-wrap gap-2">
            <template v-if="isPaged(row)">
              <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="openAssessment(row.id)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.eye" /></svg>{{ t('nonprofitTaxJ6.openEvidence') }}</button>
              <button v-for="format in (['pdf', 'xlsx'] as const)" :key="format" type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :data-test="'download-' + format" @click="downloadDocument(row.id, format)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.download" /></svg>{{ t('nonprofitTaxJ6.download.' + format) }}</button>
              <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="downloadExport(row.id)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.download" /></svg>{{ t('nonprofitTaxJ6.downloadNdjson') }}</button>
            </template>
            <button v-if="canWithdraw(row)" type="button" data-test="withdraw" class="whitespace-nowrap" :class="btnOutline('warning')" :disabled="busy" @click="startHistoryAction('withdraw', row)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.uturn" /></svg>{{ t('nonprofitTaxJ6.withdraw') }}</button>
            <button v-if="canConvert(row)" type="button" data-test="convert" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="busy" @click="startHistoryAction('convert', row)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitTaxJ6.convert') }}</button>
          </div>
        </div>
        <div v-if="historyAction && historyAction.row.id === row.id" data-test="history-action" class="mt-4 space-y-3 border-t border-neutral-200 pt-4">
          <p class="text-sm text-warning-700">{{ t('nonprofitTaxJ6.' + historyAction.kind + 'Hint') }}</p>
          <label :class="formLabel">{{ t('nonprofitTaxJ6.actionReason') }}<textarea v-model="historyReason" data-test="history-reason" rows="2" maxlength="500" :class="formTextarea" class="mt-1" /></label>
          <div class="flex flex-wrap items-center gap-3">
            <label class="flex items-start gap-2 text-sm"><input v-model="historyAcknowledged" data-test="history-ack" type="checkbox" class="mt-1" /><span>{{ t('nonprofitTaxJ6.' + historyAction.kind + 'Acknowledge') }}</span></label>
            <button type="button" data-test="history-confirm" class="whitespace-nowrap" :class="historyAction.kind === 'withdraw' ? btnOutline('warning') : btnOutline('primary')" :disabled="busy || !historyAcknowledged || !historyReason.trim()" @click="runHistoryAction"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.' + historyAction.kind) }}</button>
            <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="historyAction = null"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('nonprofitTaxJ6.cancel') }}</button>
          </div>
        </div>
      </article>
      <p v-if="!history.rows.length" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.noHistory') }}</p>
      <div class="flex flex-wrap gap-2"><button type="button" :class="btnOutline('neutral')" :disabled="!historyBack.length" @click="historyPrevious"><svg class="h-4 w-4 shrink-0 rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.previous') }}</button><button type="button" data-test="history-next" :class="btnOutline('neutral')" :disabled="!history.after" @click="historyNext"><svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}</button></div>
      <J6AssessmentEvidence v-if="selectedAssessment" :key="selectedAssessment" :supplier-id="props.supplierId" :period-id="props.periodId" :assessment-id="selectedAssessment" :as-of="periodEnd" @failed="report" />
    </section>

    <p v-if="loading" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.loading') }}</p>
  </div>
</template>
