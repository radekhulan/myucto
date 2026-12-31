<script setup lang="ts">
import TabIcon from '@/components/ui/TabIcon.vue'
/**
 * Firma → Datová schránka.
 *
 * Průřezový kanál podání: DPH, kontrolní i souhrnné hlášení, DPPO, přehledy
 * zdravotním pojišťovnám. Ne mzdová odbočka.
 *
 * ── Dvě věci, které musí být na první pohled vidět ──────────────────────────
 * 1. **„Doručeno" není „zpracováno".** Datovka vrací doručenku, tedy důkaz
 *    o doručení. Stav podání proto ukazujeme dvěma odznaky vedle sebe —
 *    dopravu a vyřízení — a nikdy je neslučujeme do jednoho.
 * 2. **Vybírání schránky je právní úkon.** Vyzvednutí zprávy ji doručí
 *    (§ 17 odst. 3 zák. 300/2008 Sb.) a rozjede lhůty, takže se zapíná
 *    vědomě, s vysvětlením, a ne přepínačem bez kontextu.
 */
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { promptDialog } from '@/composables/useConfirmDialog'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import type { IsdsStoredAccess } from '@/api/isdsAccess'
import { isAxiosError } from 'axios'
import { epoSubmissionsApi } from '@/api/epoSubmissions'
import { EPO_XML_UPLOAD_URL, INCOME_TAX_FORMS } from '@/utils/epoAttemptState'
import { navigateFullPage } from '@/workspace/fullPageNavigation'
import { pageLocation, replacePageLocation } from '@/workspace/pageLocation'
import {
  dataBoxApi,
  type AcceptanceState,
  type DataBoxCredential,
  type DataBoxArchiveFolder,
  type DataBoxInboxStorageSetting,
  type DefectGround,
  type DefectNotice,
  type DeliveryBasis,
  type DispatchState,
  type GatewaySessionState,
  type IsdsGatewayCapability,
  type IsdsMobileCredentialProfile,
  type InboxBrowseResult,
  type InboxCategory,
  type InboxClassification,
  type InboxMessage,
  type InboxPollState,
  type OutboxAttempt,
  type InboxPollResult,
  type OutboxSubmission,
  type ReceiptBatchResult,
  type ReceiptCandidate,
  type ReceiptUploadResult,
  type RecipientKind,
  type SharedCertificateOption,
  type SubmissionRecipient,
} from '@/api/dataBox'
import { apiErrorMessage } from '@/api/errors'
import { formatDateTime, formatUtcDateTime } from '@/composables/useFormat'
import { useAutoSlug } from '@/composables/useAutoSlug'
import { useToast } from '@/composables/useToast'
import { useWindowRefresh } from '@/composables/useWindowRefresh'
import { useSupplierStore } from '@/stores/supplier'
import { useAuthStore } from '@/stores/auth'
import { ICONS, btnFilled, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import EmptyState from '@/components/ui/EmptyState.vue'
import EnvironmentSwitch from '@/components/ui/EnvironmentSwitch.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import PeriodFilterBar from '@/components/ui/PeriodFilterBar.vue'
import { pickDefaultYear } from '@/utils/periodDefaultYear'
import DateInput from '@/components/ui/DateInput.vue'
import FilterBar, { type FilterChip } from '@/components/ui/FilterBar.vue'
import Modal from '@/components/ui/Modal.vue'
import SortableTh from '@/components/ui/SortableTh.vue'
import InboxCategoryManager from '@/components/submission/InboxCategoryManager.vue'
import InboxCategoryNav from '@/components/submission/InboxCategoryNav.vue'
import IsdsAccessSetup from '@/components/submission/IsdsAccessSetup.vue'
import IsdsSendMethods from '@/components/submission/IsdsSendMethods.vue'
import IsdsSavedAccessPicker from '@/components/submission/IsdsSavedAccessPicker.vue'
import { useIsdsSavedAccess } from '@/components/submission/useIsdsSavedAccess'
import { inboxCategoryLabel, inboxCategoryTone } from '@/utils/databoxInboxCategories'
import {
  INBOX_QUERY_KEYS,
  activeInboxFilterCount,
  defaultSortOrder,
  emptyInboxFilters,
  inboxFiltersToApiParams,
  inboxFiltersToQuery,
  parseInboxFilters,
  toggleInboxSort,
  type InboxFilters,
  type InboxSort,
} from '@/utils/databoxInboxFilters'

const { t } = useI18n()
const toast = useToast()
const supplierStore = useSupplierStore()
const auth = useAuthStore()
const canDownloadTaxXml = computed(() => auth.isClientRole || !auth.canRead('reports')
  ? auth.canRead('reports.submissions')
  : auth.canRead('reports.export'))

type Tab = 'access' | 'outbox' | 'inbox' | 'notices' | 'recipients'
const tab = ref<Tab>('access')
/*
 * Zvýrazněná zpráva z odkazu (`?tab=outbox&outbox=42`).
 *
 * Why: mzdové podání sem posílá účetní z úplně jiné obrazovky se zprávou, která
 * teprve čeká na odeslání. Bez zvýraznění přistála v seznamu, kde jsou všechny
 * zprávy stejné, a musela svou hledat podle názvu souboru.
 */
const focusOutboxId = ref<number | null>(null)
let focusIncomeTax = false
const deletingCredential = ref(false)

async function removeCredential() {
  const current = currentCredential.value
  if (!current || deletingCredential.value) return
  if (!window.confirm(t('databox.access.deleteCredentialConfirm', { box: current.box_id }))) return
  deletingCredential.value = true
  try {
    await dataBoxApi.deleteCredential(environment.value)
    toast.success(t('databox.access.credentialDeleted'))
    certLabel.value = ''
    certBoxId.value = ''
    certPassword.value = ''
    certFile.value = null
    certCredentialId.value = null
    await loadAll()
  } catch (error) {
    toast.error(apiErrorMessage(error, t('databox.access.credentialDeleteFailed')))
  } finally {
    deletingCredential.value = false
  }
}
const environment = ref<'production' | 'test'>('production')
const loading = ref(true)
const saving = ref(false)
const busyId = ref<number | null>(null)
const privacyBusyId = ref<number | null>(null)
const reprocessBusyId = ref<number | null>(null)

const credentials = ref<DataBoxCredential[]>([])
const recipients = ref<SubmissionRecipient[]>([])
const outbox = ref<OutboxSubmission[]>([])
// Fronta roste každý měsíc a podání se z ní nemažou, takže se listuje —
// dřív se vracelo prvních 100 řádků a o zbytku obrazovka mlčela.
const outboxPageSize = 25
const outboxTotal = ref(0)
const outboxOffset = ref(0)
const outboxPage = computed(() => Math.floor(outboxOffset.value / outboxPageSize) + 1)
// Rychlý filtr podle DATA ZPRÁVY — podle toho, co je ve výpisu vidět.
// Každá záložka má vlastní: jsou to dva nezávislé seznamy s jinými daty.
const outboxYear = ref<number | null>(null)
const outboxMonth = ref<number | null>(null)
const outboxYears = ref<number[]>([])
/*
 * Filtry příchozích zpráv žijí v URL (`?tab=inbox&category=3&read=unread`),
 * aby šel výběr poslat odkazem a přežil obnovení stránky. Odkaz s filtry má
 * přednost před předvolbou roku — „Vše" z odkazu se nepřepíše letoškem.
 */
const route = useRoute()
const router = useRouter()
if (route.query.environment === 'test' && auth.submissionTestEnvironmentAllowed) environment.value = 'test'
const inboxFromUrl = route.query.tab === 'inbox'
const inboxFilters = ref<InboxFilters>(inboxFromUrl ? parseInboxFilters(route.query) : emptyInboxFilters())
const inboxSearchDraft = ref(inboxFilters.value.q)
const inboxYear = computed<number | null>({
  get: () => inboxFilters.value.year,
  set: value => { inboxFilters.value.year = value },
})
const inboxMonth = computed<number | null>({
  get: () => inboxFilters.value.month,
  set: value => { inboxFilters.value.month = value },
})
const inboxYears = ref<number[]>([])

/**
 * Předvolba roku, aby „leden" znamenal konkrétní leden.
 *
 * Roky zná až odpověď serveru, takže se předvolba dá nastavit teprve po prvním
 * načtení a seznam se pro ni musí načíst znovu. Vlajka hlídá, že se to stane
 * právě jednou — jinak by šlo o nekonečné kolo — a zároveň že uživatelovo
 * pozdější „Vše" nikdo nepřepíše zpátky.
 */
const defaultYearsApplied = ref(false)

function ensureDefaultYears(): boolean {
  if (defaultYearsApplied.value) return false
  defaultYearsApplied.value = true
  let changed = false
  const outboxDefault = pickDefaultYear(outboxYears.value)
  if (!focusIncomeTax && outboxYear.value === null && outboxDefault !== null) {
    outboxYear.value = outboxDefault
    changed = true
  }
  const inboxDefault = pickDefaultYear(inboxYears.value)
  if (!inboxFromUrl && inboxYear.value === null && inboxDefault !== null) {
    inboxYear.value = inboxDefault
    changed = true
  }
  return changed
}

async function applyOutboxPeriod(next: { year?: number | null; month?: number | null }) {
  if (next.year !== undefined) outboxYear.value = next.year
  if (next.month !== undefined) outboxMonth.value = next.month
  // Jiný filtr má vlastní počet řádků; zůstat na páté stránce by ukázalo prázdno.
  outboxOffset.value = 0
  await loadAll()
}

async function applyInboxPeriod(next: { year?: number | null; month?: number | null }) {
  await applyInboxFilters({
    ...(next.year !== undefined ? { year: next.year } : {}),
    ...(next.month !== undefined ? { month: next.month } : {}),
  })
}
const inbox = ref<InboxMessage[]>([])
const inboxVisibility = ref<'active' | 'hidden'>('active')
// Schránka roste každý měsíc a mazat se z ní nesmí, takže se listuje.
const inboxPageSize = 25
const inboxTotal = ref(0)
const inboxPage = computed(() => inboxFilters.value.page)
const inboxCategories = ref<InboxCategory[]>([])
const inboxFacets = ref<NonNullable<InboxBrowseResult['facets']> | null>(null)
const inboxSenders = ref<NonNullable<InboxBrowseResult['senders']>>([])
const inboxLoading = ref(false)
const categoryManagerOpen = ref(false)
const readBusyId = ref<number | null>(null)
const assignTarget = ref<InboxMessage | null>(null)
const assignCategoryId = ref<number | ''>('')
const assignToSender = ref(false)
const assignBusy = ref(false)
/** Kategorie umí jen server s migrací 1982 — starší vrací holý seznam. */
const inboxSupportsCategories = computed(() => inboxFacets.value !== null)
const inboxCategoriesById = computed(() => new Map(inboxCategories.value.map(category => [category.id, category])))
const inboxActiveFilterCount = computed(() => activeInboxFilterCount(inboxFilters.value))
const inboxSort = computed(() => ({ key: inboxFilters.value.sort, dir: inboxFilters.value.order }))
const inboxClassificationOptions: InboxClassification[] = [
  'delivery_receipt', 'cssz_protocol', 'health_insurer_response', 'tax_office_response', 'unclassified',
]

function inboxBrowseParams() {
  return inboxFiltersToApiParams(inboxFilters.value, inboxPageSize, inboxVisibility.value)
}

function applyInboxResult(result: InboxBrowseResult) {
  inbox.value = result.items
  inboxTotal.value = result.total ?? result.items.length
  inboxYears.value = result.years ?? []
  pollState.value = result.state
  inboxCategories.value = result.categories ?? []
  inboxFacets.value = result.facets ?? null
  inboxSenders.value = result.senders ?? []
}

/** Filtry do URL — ostatní parametry stránky (např. `outbox`) zůstávají. */
function syncInboxQuery() {
  const rest = Object.fromEntries(
    Object.entries(route.query).filter(([key]) => !(INBOX_QUERY_KEYS as readonly string[]).includes(key)),
  )
  void router.replace({ query: { ...rest, tab: 'inbox', ...inboxFiltersToQuery(inboxFilters.value) } })
}

async function reloadInbox() {
  inboxLoading.value = true
  try {
    applyInboxResult(await dataBoxApi.browseInbox(environment.value, inboxBrowseParams()))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    inboxLoading.value = false
  }
}

/*
 * Odchod na jinou záložku odstraní filtry zpráv z URL — jinak by obnovení
 * stránky vrátilo uživatele zpátky do příchozích zpráv. Návrat je zapíše znovu.
 */
watch(tab, next => {
  if (next === 'inbox') {
    if (route.query.tab !== 'inbox') syncInboxQuery()
    return
  }
  if (route.query.tab !== 'inbox') return
  const rest = Object.fromEntries(
    Object.entries(route.query).filter(([key]) => key !== 'tab' && !(INBOX_QUERY_KEYS as readonly string[]).includes(key)),
  )
  void router.replace({ query: rest })
})

/** Každá změna filtru vrací na první stránku — jiný výběr má jiný počet stránek. */
async function applyInboxFilters(next: Partial<InboxFilters>) {
  inboxFilters.value = { ...inboxFilters.value, page: 1, ...next }
  syncInboxQuery()
  await reloadInbox()
}

async function submitInboxSearch() {
  if (inboxSearchDraft.value.trim() === inboxFilters.value.q.trim()) return
  await applyInboxFilters({ q: inboxSearchDraft.value.trim() })
}

async function clearInboxFilter(key: string) {
  const reset: Partial<InboxFilters> = {}
  if (key === 'q') { reset.q = ''; inboxSearchDraft.value = '' }
  if (key === 'sender') reset.sender = null
  if (key === 'type') reset.type = null
  if (key === 'direction') reset.direction = null
  if (key === 'read') reset.read = null
  if (key === 'attachments') reset.attachments = false
  await applyInboxFilters(reset)
}

async function clearAllInboxFilters() {
  inboxSearchDraft.value = ''
  await applyInboxFilters({ q: '', sender: null, type: null, direction: null, read: null, attachments: false })
}

async function toggleInboxSortColumn(key: string) {
  await applyInboxFilters(toggleInboxSort(inboxFilters.value, key as InboxSort))
}

function eventValue(event: Event): string {
  return (event.target as HTMLInputElement | HTMLSelectElement).value
}

async function onInboxSortSelect(event: Event) {
  const sort = eventValue(event) as InboxSort
  await applyInboxFilters({ sort, order: defaultSortOrder(sort) })
}

async function onInboxSelect(key: 'sender' | 'type' | 'direction' | 'read', event: Event) {
  const value = eventValue(event)
  await applyInboxFilters({ [key]: value === '' ? null : value } as Partial<InboxFilters>)
}

const inboxFilterChips = computed<FilterChip[]>(() => {
  const f = inboxFilters.value
  const chips: FilterChip[] = []
  if (f.q.trim() !== '') chips.push({ key: 'q', label: t('databox.inboxBrowse.search'), value: f.q })
  if (f.sender !== null) {
    const sender = inboxSenders.value.find(row => row.box_id === f.sender)
    chips.push({ key: 'sender', label: t('databox.inboxBrowse.filters.sender'), value: sender?.name ?? f.sender })
  }
  if (f.type !== null) chips.push({ key: 'type', label: t('databox.inboxBrowse.filters.type'), value: t(`databox.classification.${f.type}`) })
  if (f.direction !== null) {
    chips.push({ key: 'direction', label: t('databox.inboxBrowse.filters.direction'), value: t(`databox.inboxBrowse.filters.${f.direction}`) })
  }
  if (f.read !== null) {
    chips.push({
      key: 'read',
      label: t('databox.inboxBrowse.filters.read'),
      value: f.read === 'unread' ? t('databox.inboxBrowse.filters.unread') : t('databox.inboxBrowse.filters.readOnly'),
    })
  }
  if (f.attachments) chips.push({ key: 'attachments', value: t('databox.inboxBrowse.filters.attachments') })
  return chips
})

function inboxMessageCategory(message: InboxMessage): InboxCategory | null {
  if (message.category_id === null || message.category_id === undefined) return null
  return inboxCategoriesById.value.get(message.category_id)
    ?? {
      id: message.category_id,
      code: message.category_code ?? null,
      name: message.category_name ?? null,
      sort_order: 0,
      is_system: (message.category_code ?? null) !== null,
    }
}

function isInboxUnread(message: InboxMessage): boolean {
  return inboxSupportsCategories.value && !message.read_at
}

async function setInboxRead(message: InboxMessage, read: boolean) {
  readBusyId.value = message.id
  try {
    const item = await dataBoxApi.markInboxRead(message.id, read)
    inbox.value = inbox.value.map(row => (row.id === item.id ? { ...row, read_at: item.read_at, read_by: item.read_by } : row))
    await reloadInbox()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    readBusyId.value = null
  }
}

const inboxMarkingAllRead = ref(false)

async function markAllInboxRead() {
  inboxMarkingAllRead.value = true
  try {
    const count = await dataBoxApi.markAllInboxRead({ ...inboxBrowseParams(), environment: environment.value })
    toast.success(t('databox.inboxBrowse.markedAllRead', { count }))
    await reloadInbox()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    inboxMarkingAllRead.value = false
  }
}

/** Otevření zprávy ji označí jako přečtenou; navigaci to nesmí zdržet ani zastavit. */
function openInboxMessage(message: InboxMessage) {
  if (inboxSupportsCategories.value && !message.read_at) {
    void dataBoxApi.markInboxRead(message.id, true).catch(() => undefined)
  }
}

function startAssign(message: InboxMessage) {
  assignTarget.value = message
  assignCategoryId.value = message.category_id ?? ''
  assignToSender.value = false
}

async function saveAssign() {
  const target = assignTarget.value
  if (!target || assignCategoryId.value === '') return
  assignBusy.value = true
  try {
    const applyToSender = assignToSender.value && !!target.sender_box_id
    await dataBoxApi.assignInboxCategory(target.id, assignCategoryId.value, applyToSender)
    toast.success(t(applyToSender ? 'databox.inboxBrowse.assign.savedWithRule' : 'databox.inboxBrowse.assign.saved'))
    assignTarget.value = null
    await reloadInbox()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    assignBusy.value = false
  }
}
const pollState = ref<InboxPollState | null>(null)
const inboxStorageItems = ref<DataBoxInboxStorageSetting[]>([])
const inboxArchiveFolders = ref<DataBoxArchiveFolder[]>([])
const selectedInboxArchiveFolderId = ref<number | ''>('')
const attempts = ref<Record<number, OutboxAttempt[]>>({})
const expanded = ref<number | null>(null)

// ── Ruční cesta: člověk odešle, člověk přinese doručenku ─────────────────────
// Strojový transport do ISDS nasazený není, takže tohle není nouzový režim,
// ale běžný provoz. UI proto nesmí jen konstatovat stav — musí říct, co udělat.
const unmatchedReceipts = ref<InboxMessage[]>([])
const receiptCandidates = ref<Record<number, ReceiptCandidate[]>>({})
const lastUpload = ref<ReceiptUploadResult | null>(null)
const receiptInput = ref<HTMLInputElement | null>(null)
const uploadTargetId = ref<number | null>(null)
const markSentFor = ref<number | null>(null)
const markSentMessageId = ref('')
const markSentAt = ref('')
const localTimeZone = Intl.DateTimeFormat().resolvedOptions().timeZone

// ── Přístup konkrétní firmy ──────────────────────────────────────────────────
// Odesílací brána nechává volbu přihlášení na oficiální stránce ISDS. Uložený
// systémový certifikát je samostatná možnost pro serverové operace této firmy.
const certLabel = ref('')
const certBoxId = ref('')
const certPassword = ref('')
const certFile = ref<File | null>(null)
const certFileInput = ref<HTMLInputElement | null>(null)

/*
 * Odkud se certifikát vezme.
 *
 * Why: aplikace má jeden trezor certifikátů (Systém → Elektronické podpisy)
 * a mzdová podání z něj jen vybírají. Datovka si dosud držela vlastní kopii,
 * takže týž klíč se nahrával podruhé — a při obnově se měnil na víc místech,
 * aniž by kterékoli z nich řeklo, že ta zbylá jsou prošlá. Výběr z trezoru je
 * proto výchozí; nahrání souboru zůstává pro certifikát, který v trezoru není.
 */
const certSource = ref<'vault' | 'file'>('vault')
const certCredentialId = ref<number | null>(null)
const sharedCertificates = ref<SharedCertificateOption[]>([])

const currentCredential = computed(
  () => credentials.value.find(c => c.environment === environment.value) ?? null,
)

const selectedSharedCertificate = computed(
  () => sharedCertificates.value.find(c => c.id === certCredentialId.value) ?? null,
)

/**
 * Platnost patří k popisku, ne do nápovědy pod ním. Právě proto se celý trezor
 * sjednocoval: dokud měl každý kanál vlastní kopii, prošlý certifikát se poznal
 * až z odmítnutého podání.
 */
function sharedCertificateOptionLabel(item: SharedCertificateOption): string {
  const validTo = item.valid_to ?? '—'
  return item.expired
    ? t('databox.access.sharedCertificateExpiredOption', { label: item.label, validTo })
    : t('databox.access.sharedCertificateOption', { label: item.label, validTo })
}

const currentInboxStorage = computed(
  () => inboxStorageItems.value.find(item => item.environment === environment.value) ?? null,
)

const inboxArchiveFolderOptions = computed(() => {
  const byId = new Map(inboxArchiveFolders.value.map(folder => [folder.id, folder]))
  return inboxArchiveFolders.value.map(folder => {
    const path = [folder.name]
    let parentId = folder.parent_id
    const visited = new Set<number>([folder.id])
    while (parentId !== null && !visited.has(parentId)) {
      visited.add(parentId)
      const parent = byId.get(parentId)
      if (!parent) break
      path.unshift(parent.name)
      parentId = parent.parent_id
    }
    return { id: folder.id, label: path.join(' / ') }
  }).sort((a, b) => a.label.localeCompare(b.label, undefined, { sensitivity: 'base' }))
})

// ── Jednorázové ruční načtení inboxu ────────────────────────────────────────
// Tohle není plánovač ani trvalé povolení. Volba přihlášení je na kartě stále
// viditelná; uživatel potvrdí právní účinek a spustí právě jeden síťový dotaz.
type InboxAuthMethod = 'mobile_key' | 'password' | 'saved' | 'sms' | 'certificate'

function inboxMethods(hasSavedAccess: boolean): InboxAuthMethod[] {
  return hasSavedAccess
    ? ['mobile_key', 'password', 'saved', 'sms', 'certificate']
    : ['mobile_key', 'password', 'sms', 'certificate']
}

function inboxMethodText(method: InboxAuthMethod, type: 'title' | 'description') {
  return t(method === 'saved' ? `databox.savedAccess.${type}` : `databox.inbox.auth.${method}.${type}`)
}

const inboxAuthMethod = ref<InboxAuthMethod>('mobile_key')
const inboxAccess = useIsdsSavedAccess(() => environment.value, 'receive', () => tab.value === 'inbox')
const canUseInboxSavedAccess = inboxAccess.canUseSelected
inboxAccess.preferSaved(() => { if (inboxAuthMethod.value === 'mobile_key') inboxAuthMethod.value = 'saved' })
const inboxAuthMethods = computed(() => inboxMethods(inboxAccess.state.choices.length > 0 || inboxAuthMethod.value === 'saved'))
const inboxAcknowledged = ref(false)
const inboxUsername = ref('')
const inboxPassword = ref('')
const mobileCommunicationCode = ref('')
const mobileFlowToken = ref('')
const mobileStatus = ref('')
const savedMobileCredential = ref<IsdsMobileCredentialProfile | null>(null)
const rememberMobileCredential = ref(false)
const smsFlowToken = ref('')
const smsCode = ref('')
const smsStatus = ref('')
let mobileStatusTimer: ReturnType<typeof setTimeout> | null = null

// ── Recipient form ───────────────────────────────────────────────────────────
const recipientCode = ref('')
const recipientName = ref('')
const recipientBusinessId = ref('')
const recipientAddress = ref('')
const recipientKind = ref<RecipientKind>('tax_office')
const recipientBoxId = ref('')
const recipientSource = ref('')
const recipientEditing = ref(false)
const recipientEditingDefault = ref(false)
const recipientCodeSlug = useAutoSlug(value => { recipientCode.value = value }, { maxLen: 48 })

const recipientsWithoutBox = computed(() => recipients.value.filter(r => !r.has_box_id))

// ── Výzvy k odstranění vad (§ 74 daňového řádu) ──────────────────────────────
// Aplikace výzvy z došlých zpráv sama nerozpoznává — úřad naši spisovou značku
// opakovat nemusí a výzva přijde jako běžná zpráva pro člověka. Eviduje je
// proto uživatel, a UI o tom musí mluvit nahlas: prázdný seznam tady znamená
// „žádná zaevidovaná", ne „žádná nepřišla".
const notices = ref<DefectNotice[]>([])
const noticesSupported = ref(true)
const noticesHint = ref('')
const noticeForm = ref({
  inbox_message_id: null as number | null,
  outbox_id: null as number | null,
  notice_reference: '',
  defect_ground: 'unknown' as DefectGround,
  delivered_on: '',
  respond_by_on: '',
  stated_period_days: null as number | null,
  note: '',
})
const answerFor = ref<number | null>(null)
const answerDate = ref('')

const noticesNeedingAttention = computed(
  () => notices.value.filter(n => n.assessment.needs_attention).length,
)

/**
 * Barva podle toho, co uživateli hrozí — ne podle toho, jak stav zní.
 * „Nevíme" dostává varovnou, ne neutrální: neznalost lhůty je problém,
 * který někdo musí dořešit, ne klidový stav.
 */
function noticeTone(notice: DefectNotice): string {
  switch (notice.assessment.outcome) {
    case 'ineffective': return 'bg-danger-50 text-danger-700 dark:bg-danger-900/30 dark:text-danger-200'
    case 'penalty_risk': return 'bg-warning-50 text-warning-700 dark:bg-warning-900/30 dark:text-warning-200'
    case 'cured': return 'bg-success-50 text-success-700 dark:bg-success-900/30 dark:text-success-200'
    default: return notice.assessment.needs_attention
      ? 'bg-warning-50 text-warning-700 dark:bg-warning-900/30 dark:text-warning-200'
      : 'bg-neutral-100 text-neutral-600'
  }
}

/** Doručení: běžící lhůta je jiný stav než „nevíme" a nesmí splynout. */
function deliveryTone(basis: DeliveryBasis | undefined): string {
  switch (basis) {
    case 'login':
    case 'login_or_fiction': return 'bg-success-50 text-success-700 dark:bg-success-900/30 dark:text-success-200'
    case 'fiction': return 'bg-primary-50 text-primary-700 dark:bg-primary-900/30 dark:text-primary-200'
    case 'pending': return 'bg-warning-50 text-warning-700 dark:bg-warning-900/30 dark:text-warning-200'
    default: return 'bg-neutral-100 text-neutral-600'
  }
}

/**
 * Doprava a vyřízení jako dva NEZÁVISLÉ odznaky.
 *
 * Kdyby to byl jeden štítek, „doručeno" by nutně splynulo se „zpracováno" —
 * a přesně na téhle záměně projekt už jednou doplatil.
 */
function dispatchTone(state: DispatchState): string {
  switch (state) {
    case 'ready': return 'bg-neutral-100 text-neutral-700'
    case 'sending': return 'bg-primary-50 text-primary-700 dark:bg-primary-900/30 dark:text-primary-200'
    case 'send_uncertain': return 'bg-warning-50 text-warning-700 dark:bg-warning-900/30 dark:text-warning-200'
    case 'sent': return 'bg-primary-50 text-primary-700 dark:bg-primary-900/30 dark:text-primary-200'
    case 'delivered': return 'bg-success-50 text-success-700 dark:bg-success-900/30 dark:text-success-200'
    case 'failed': return 'bg-danger-50 text-danger-700 dark:bg-danger-900/30 dark:text-danger-200'
    default: return 'bg-neutral-100 text-neutral-600'
  }
}

function acceptanceTone(state: AcceptanceState): string {
  switch (state) {
    case 'accepted': return 'bg-success-50 text-success-700 dark:bg-success-900/30 dark:text-success-200'
    case 'rejected': return 'bg-danger-50 text-danger-700 dark:bg-danger-900/30 dark:text-danger-200'
    // `unknown` je u datovky legitimní KONCOVÝ stav, ne mezistupeň — proto
    // neutrální šeď, ne varovná barva. Není to porucha, je to fakt.
    default: return 'bg-neutral-100 text-neutral-600'
  }
}

/** Uzavřená zpráva s přiznáním, jejíž odeslání se doložilo až dodatečně. Stav fronty už změnit nejde. */
function provenSent(row: OutboxSubmission): boolean {
  return row.resend_blocked === true && !!row.external_message_id && ['failed', 'cancelled'].includes(row.dispatch_state)
}

/** Dodáním splněná povinnost: úřad se nevyjádří a nikdo na něj nečeká. */
function settledByDelivery(row: OutboxSubmission): boolean {
  return row.settles_on_delivery === true
    && row.dispatch_state === 'delivered'
    && row.acceptance_state === 'unknown'
}

function outboxAcceptanceLabel(row: OutboxSubmission): string {
  if (settledByDelivery(row)) return t('databox.acceptance.settled_by_delivery')
  if (row.settles_on_delivery === true && row.acceptance_state === 'unknown') {
    return t('databox.acceptance.no_authority_result')
  }
  return t(`databox.acceptance.${row.acceptance_state}`)
}

function outboxAcceptanceTone(row: OutboxSubmission): string {
  return acceptanceTone(settledByDelivery(row) ? 'accepted' : row.acceptance_state)
}

function scrollToReceiptsBatch() {
  document.querySelector('[data-test="outbox-receipts-batch"]')?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

/**
 * Právě jedna plná primární akce podle stavu — zbytek outline.
 *
 * U datovky je primární „Odeslat": rozbalí společný výběr cest odeslání
 * (brána, Mobilní klíč, jméno a heslo, SMS kód, certifikát) — tentýž, jaký
 * nabízí daňová a mzdová podání. Ruční zápis odeslání zůstává vedle jako
 * outline.
 */
function primaryAction(row: OutboxSubmission): 'send' | 'confirm' | 'resolve' | 'uploadReceipt' | null {
  if (row.sent_at_required) return null
  if (row.dispatch_state === 'send_uncertain' || row.dispatch_state === 'sending') return 'resolve'
  // `failed` nabízí totéž co `ready`: neúspěšný pokus není konec cesty. Chyby,
  // na kterých odesílání padá, nastávají před zpracováním u úřadu, takže tam nic
  // neleží a zpráva je pořád platná. Bez toho zůstala připravená zpráva viset
  // bez jediného tlačítka.
  if (row.resend_blocked) return null
  if (row.dispatch_state === 'ready' || row.dispatch_state === 'failed') {
    return row.channel === 'isds' ? 'send' : 'confirm'
  }
  if (row.dispatch_state === 'sent' && row.channel === 'isds' && !row.receipt_document_id) return 'uploadReceipt'
  return null
}

function isIncomeTaxMessage(row: OutboxSubmission): boolean {
  return row.channel === 'isds' && row.artifact_kind === 'tax_submission' && INCOME_TAX_FORMS.includes(row.agenda_code.toLowerCase())
}

/** Přiznání, které znovu poslat nejde, může přesto dostat číslo zprávy: je to důkaz, že odešlo. */
function canMarkSent(row: OutboxSubmission): boolean {
  if (isIncomeTaxMessage(row)) {
    if (row.sent_at_required) return true
    return !row.external_message_id && ['ready', 'send_uncertain', 'failed', 'cancelled'].includes(row.dispatch_state)
  }
  return primaryAction(row) === 'send'
    || (row.channel === 'isds' && row.resend_blocked === true && !row.external_message_id)
}

/** Ukazuje se u připraveného ISDS podání: konkrétní postup, ne obecná nápověda. */
function needsManualSteps(row: OutboxSubmission): boolean {
  return row.channel === 'isds'
    && !row.resend_blocked && !row.sent_at_required
    && (row.dispatch_state === 'ready' || row.dispatch_state === 'failed')
}

async function loadAll() {
  const authScope = inboxAccess.scope.value
  loading.value = true
  try {
    const storagePromise = typeof dataBoxApi.inboxStorage === 'function'
      ? dataBoxApi.inboxStorage().catch(() => ({ items: [], folders: [] }))
      : Promise.resolve({ items: [], folders: [] })
    // Nabídka z trezoru nesmí shodit celou obrazovku, když ji instalace
    // (starší API) neumí — bez ní se jen nedá vybírat a zbude nahrání souboru.
    const sharedPromise = typeof dataBoxApi.sharedCertificates === 'function'
      ? dataBoxApi.sharedCertificates().catch(() => [] as SharedCertificateOption[])
      : Promise.resolve([] as SharedCertificateOption[])
    const [creds, recips, out, inb, unmatched, mobileProfile, storage, shared] = await Promise.all([
      dataBoxApi.credentials(),
      dataBoxApi.recipients(),
      dataBoxApi.outbox(
        environment.value,
        outboxPageSize,
        outboxOffset.value,
        outboxYear.value,
        outboxMonth.value,
      ),
      dataBoxApi.browseInbox(environment.value, inboxBrowseParams()),
      // Nespárovaná doručenka nesmí zmizet z očí — načítá se vždycky, ne až
      // na vyžádání.
      dataBoxApi.unmatchedReceipts(environment.value).catch(() => [] as InboxMessage[]),
      dataBoxApi.mobileKeyProfile(environment.value).catch(() => ({
        saved: false as const,
        username: null,
        environment: environment.value,
      })),
      storagePromise,
      sharedPromise,
    ])
    credentials.value = creds
    sharedCertificates.value = shared
    // Bez čeho vybírat není co nabízet — pak zbývá jediná cesta, nahrání souboru.
    if (shared.length === 0) certSource.value = 'file'
    const linked = creds.find(c => c.environment === environment.value)?.credential_id ?? null
    if (linked !== null && certCredentialId.value === null) {
      certCredentialId.value = linked
      certSource.value = 'vault'
    }
    // Firma bez uloženého přístupu: certifikát povolený z trezoru se rovnou
    // předvybere, ať se u každé z desítek firem nemusí vybírat znovu.
    const hasCredential = creds.some(c => c.environment === environment.value)
    if (!hasCredential && certCredentialId.value === null) {
      const preferred = shared.find(c => c.valid_now && !c.expired) ?? shared.find(c => !c.expired) ?? null
      if (preferred) {
        certCredentialId.value = preferred.id
        certSource.value = 'vault'
      }
    }
    recipients.value = recips
    outbox.value = out.items
    outboxTotal.value = out.total
    outboxYears.value = out.years ?? []
    applyInboxResult(inb)
    unmatchedReceipts.value = unmatched
    inboxStorageItems.value = storage.items
    inboxArchiveFolders.value = storage.folders
    selectedInboxArchiveFolderId.value = storage.items.find(item => item.environment === environment.value)?.base_folder_id ?? ''
    // Uložený přístup je jeden na firmu, uživatele a prostředí, takže se
    // předvyplní všude, kde se do schránky přihlašuje. Nechat pole prázdné
    // jen v dávce doručenek by vypadalo, že tam uložený přístup neplatí.
    if (authScope === inboxAccess.scope.value) savedMobileCredential.value = mobileProfile
    if (authScope === inboxAccess.scope.value && mobileProfile.saved && mobileProfile.username) {
      if (inboxAuthMethod.value === 'mobile_key' && inboxUsername.value === '') {
        inboxUsername.value = mobileProfile.username
      }
      if (receiptsAuthMethod.value === 'mobile_key' && receiptsUsername.value === '') {
        receiptsUsername.value = mobileProfile.username
      }
    }
    await loadNotices()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    loading.value = false
  }
  if (ensureDefaultYears()) {
    await loadAll()
  }
}

async function saveInboxArchiveFolder() {
  saving.value = true
  try {
    const item = await dataBoxApi.saveInboxStorage(
      environment.value,
      selectedInboxArchiveFolderId.value === '' ? null : selectedInboxArchiveFolderId.value,
      currentInboxStorage.value?.row_version ?? 0,
    )
    inboxStorageItems.value = [
      ...inboxStorageItems.value.filter(row => row.environment !== environment.value),
      ...(item ? [item] : []),
    ]
    toast.success(t('databox.inbox.archive.saved'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
    await loadAll()
  } finally {
    saving.value = false
  }
}

function canManageInboxPrivacy(message: InboxMessage): boolean {
  return message.classification === 'unclassified' && message.matched_outbox_id === null
}

/**
 * Zprávu má smysl zpracovat znovu, dokud je po ruce její uložený originál.
 * Nabízí se u úředních odpovědí, protože právě u nich se z přílohy přebírá
 * výsledek podání; u nezařazené pošty by tlačítko nic nedělalo.
 */
function canReprocess(message: InboxMessage): boolean {
  return message.local_content_state === 'available'
    && !message.matched_payroll_submission_id
    && message.document_id !== null
    && message.classification !== 'unclassified'
    && message.classification !== 'delivery_receipt'
    && message.direction !== 'sent'
}

/** Výzvu k odstranění vad posílá úřad nám; naše vlastní odeslaná zpráva jí být nemůže. */
function canRecordNotice(message: InboxMessage): boolean {
  return message.direction !== 'sent' && message.classification !== 'delivery_receipt'
}

/**
 * Spárovaná zpráva vede na své podání: daňové na detail v Daních, ostatní na
 * řádek v Odchozích podáních. Bez odkazu vypadala doručenka jako nezpracovaná.
 */
function matchedTaxSubmissionLink(message: InboxMessage) {
  if (message.matched_outbox_artifact_kind !== 'tax_submission' || !message.matched_outbox_artifact_id) return null
  return { name: 'reports-submissions', query: { submission_id: String(message.matched_outbox_artifact_id) } }
}

function matchedJmhzLink(message: InboxMessage) {
  if (!message.matched_payroll_submission_id || !message.matched_payroll_period_start
      || !auth.canRead('payroll.submissions')) return null
  return {
    name: 'payroll-submissions-tab',
    params: { tab: 'transport' },
    query: {
      submission: String(message.matched_payroll_submission_id),
      period: message.matched_payroll_period_start.slice(0, 7),
      environment: environment.value,
    },
  }
}

async function showMatchedOutbox(message: InboxMessage) {
  if (message.matched_outbox_id === null) return
  focusOutboxId.value = message.matched_outbox_id
  tab.value = 'outbox'
  await nextTick()
  document.querySelector('[data-test="outbox-focused"]')?.scrollIntoView({ behavior: 'smooth', block: 'center' })
}

async function reprocessInboxMessage(message: InboxMessage) {
  reprocessBusyId.value = message.id
  try {
    const { result } = await dataBoxApi.reprocessInboxMessage(message.id, environment.value)
    if (result.code === 'inbox_payroll_vrep_linked') {
      toast.success(t('databox.inbox.matchedJmhz'))
    } else if (result.status === 'processed') {
      toast.success(t('databox.inbox.reprocessed'))
    } else if (result.code === 'jmhz_isds_protocol_already_processed') {
      // Není to chyba k řešení: doklad je v evidenci a přepsat se nesmí.
      toast.info(t('databox.inbox.reprocessAlreadyDone'))
    } else if (result.status === 'manual_review') {
      switch (result.code) {
        case 'jmhz_isds_response_unmatched':
          toast.info(t('databox.inbox.reprocessJmhzUnmatched'))
          break
        case 'jmhz_isds_response_ambiguous':
        case 'jmhz_isds_cross_channel_ambiguous':
          toast.info(t('databox.inbox.reprocessJmhzAmbiguous'))
          break
        case 'jmhz_isds_protocol_attachment_missing':
        case 'jmhz_isds_protocol_ambiguous':
        case 'jmhz_isds_protocol_untrusted':
          toast.info(t('databox.inbox.reprocessJmhzAttachment'))
          break
        default:
          toast.error(t('databox.inbox.reprocessManual', { code: result.code ?? '' }))
      }
    } else {
      toast.info(t('databox.inbox.reprocessNotApplicable'))
    }
    await reloadInbox()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    reprocessBusyId.value = null
  }
}

async function setInboxVisibility(visibility: 'active' | 'hidden') {
  if (inboxVisibility.value === visibility) return
  inboxVisibility.value = visibility
  // Jiný pohled má vlastní počet zpráv; zůstat na páté stránce by ukázalo prázdno.
  await applyInboxFilters({})
}

async function goToOutboxPage(nextPage: number) {
  const offset = Math.max(0, (nextPage - 1) * outboxPageSize)
  if (offset === outboxOffset.value) return
  outboxOffset.value = offset
  await loadAll()
}

async function goToInboxPage(nextPage: number) {
  const page = Math.max(1, nextPage)
  if (page === inboxFilters.value.page) return
  inboxFilters.value = { ...inboxFilters.value, page }
  syncInboxQuery()
  await reloadInbox()
}

async function hideInboxMessage(message: InboxMessage) {
  privacyBusyId.value = message.id
  try {
    await dataBoxApi.hideInboxMessage(message.id, message.lifecycle_row_version)
    toast.success(t('databox.inbox.privacy.hidden'))
    await loadAll()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    privacyBusyId.value = null
  }
}

async function restoreInboxMessage(message: InboxMessage) {
  privacyBusyId.value = message.id
  try {
    await dataBoxApi.restoreInboxMessage(message.id, message.lifecycle_row_version)
    toast.success(t('databox.inbox.privacy.restored'))
    await loadAll()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    privacyBusyId.value = null
  }
}

async function purgeInboxLocalContent(message: InboxMessage) {
  if (!window.confirm(t('databox.inbox.privacy.purgeConfirm'))) return
  privacyBusyId.value = message.id
  try {
    const item = await dataBoxApi.purgeInboxLocalContent(message.id, message.lifecycle_row_version)
    toast.success(t(item.local_content_state === 'purged'
      ? 'databox.inbox.privacy.purged'
      : 'databox.inbox.privacy.purgePending'))
    await loadAll()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    privacyBusyId.value = null
  }
}

// ── Doručení a jeho následky ─────────────────────────────────────────────────

async function loadNotices() {
  try {
    const result = await dataBoxApi.defectNotices(environment.value)
    notices.value = result.items
    noticesSupported.value = result.supported
    noticesHint.value = result.notice
  } catch (e) {
    // Selhání načtení NESMÍ vypadat jako „žádné výzvy". Seznam se vyprázdní,
    // ale hláška řekne, že o výzvách nic nevíme.
    notices.value = []
    noticesSupported.value = false
    noticesHint.value = apiErrorMessage(e)
  }
}

/**
 * Přepočet rozhodného dne doručení. Nesahá na schránku — jen znovu posoudí
 * už stažené zprávy, protože běžící lhůta fikce se mění pouhým během času.
 */
async function refreshDelivery() {
  saving.value = true
  try {
    const result = await dataBoxApi.refreshDelivery(environment.value)
    toast.success(t('databox.delivery.refreshed', {
      checked: result.checked,
      fiction: result.delivered_by_fiction,
    }))
    await loadAll()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    saving.value = false
  }
}

/** Předvyplní výzvu ze zprávy, kterou má uživatel před sebou. */
function startNoticeFromMessage(message: InboxMessage) {
  tab.value = 'notices'
  noticeForm.value.inbox_message_id = message.id
  noticeForm.value.delivered_on = message.delivered_on ?? ''
  noticeForm.value.notice_reference = ''
}

async function submitNotice() {
  saving.value = true
  try {
    const created = await dataBoxApi.createDefectNotice({
      environment: environment.value,
      inbox_message_id: noticeForm.value.inbox_message_id,
      outbox_id: noticeForm.value.outbox_id,
      notice_reference: noticeForm.value.notice_reference || null,
      defect_ground: noticeForm.value.defect_ground,
      delivered_on: noticeForm.value.delivered_on || null,
      respond_by_on: noticeForm.value.respond_by_on || null,
      stated_period_days: noticeForm.value.stated_period_days,
      note: noticeForm.value.note || null,
    })
    toast.success(created.created ? t('databox.notices.saved') : t('databox.notices.duplicate'))
    noticeForm.value = {
      inbox_message_id: null,
      outbox_id: null,
      notice_reference: '',
      defect_ground: 'unknown',
      delivered_on: '',
      respond_by_on: '',
      stated_period_days: null,
      note: '',
    }
    await loadNotices()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    saving.value = false
  }
}

async function submitAnswer(notice: DefectNotice) {
  if (answerDate.value === '') {
    toast.error(t('databox.notices.answerDateRequired'))
    return
  }
  busyId.value = notice.id
  try {
    await dataBoxApi.answerDefectNotice(notice.id, notice.row_version, answerDate.value)
    answerFor.value = null
    answerDate.value = ''
    await loadNotices()
    toast.success(t('databox.notices.answerSaved'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

// ── Ruční odeslání ───────────────────────────────────────────────────────────

function startMarkSent(row: OutboxSubmission) {
  markSentFor.value = markSentFor.value === row.id ? null : row.id
  markSentMessageId.value = row.sent_at_required ? row.external_message_id ?? '' : ''
  markSentAt.value = ''
}

async function submitMarkSent(row: OutboxSubmission) {
  if (!canMarkSent(row) || busyId.value === row.id) return
  const messageId = markSentMessageId.value.trim()
  if (messageId === '') {
    toast.error(t('databox.outbox.messageIdRequired'))
    return
  }
  const sentAt = isIncomeTaxMessage(row) ? new Date(markSentAt.value) : null
  if (sentAt && (!Number.isFinite(sentAt.getTime()) || sentAt.getTime() > Date.now())) {
    toast.error(t('databox.outbox.sentAtInvalid'))
    return
  }
  busyId.value = row.id
  try {
    const result = sentAt
      ? await dataBoxApi.markSentManually(row.id, messageId, sentAt.toISOString())
      : await dataBoxApi.markSentManually(row.id, messageId)
    if (result.validation?.status === 'failed') {
      // Uzavřený zůstává po zápisu čísla jen řádek s přiznáním, viz provenSent().
      const proven = ['failed', 'cancelled'].includes(result.row.dispatch_state)
      toast.error(t(proven ? 'databox.outbox.provenValidationFailed' : 'databox.outbox.validationFailed'))
    } else {
      toast.success(t(row.sent_at_required ? 'databox.outbox.sentAtSaved' : 'databox.outbox.markedSent'))
    }
    markSentFor.value = null
    markSentMessageId.value = ''
    markSentAt.value = ''
    await loadAll()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

// ── Doručenka ────────────────────────────────────────────────────────────────

/** `null` = doručenka bez určeného podání; párování hledá aplikace. */
function openReceiptPicker(outboxId: number | null) {
  uploadTargetId.value = outboxId
  receiptInput.value?.click()
}

async function onReceiptChosen(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0] ?? null
  input.value = ''
  if (!file) return

  const target = uploadTargetId.value
  saving.value = true
  lastUpload.value = null
  try {
    const result = target !== null
      ? await dataBoxApi.uploadReceiptFor(target, environment.value, file)
      : await dataBoxApi.uploadReceipt(environment.value, file)
    lastUpload.value = result
    if (result.status === 'matched') {
      toast.success(result.message)
    } else {
      // Nespárováno není chyba uživatele ani selhání — je to stav, ve kterém
      // se čeká na jeho rozhodnutí. Proto informace, ne červená hláška.
      toast.success(result.message)
    }
    await loadAll()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    saving.value = false
    uploadTargetId.value = null
  }
}

/**
 * Zprávy, ke kterým si jde dodejku vyžádat: odešly datovkou, nesou dmID (bez
 * něj se ISDS není na co zeptat) a doručenku ještě nemají.
 *
 * Dávka nic nevybírá zaškrtáváním — přihlášení do schránky je potvrzení
 * v mobilu a dělat ho zvlášť pro každou zprávu znamená, že to účetní po
 * uzávěrce přestane dělat. Jedna relace vyřídí všechno, co čeká.
 */
const receiptsAwaiting = computed(() => outbox.value.filter(row =>
  row.channel === 'isds'
  && !row.receipt_document_id
  && (row.external_message_id ?? '') !== ''
  && ['sent', 'delivered'].includes(row.dispatch_state)))

async function showCandidates(message: InboxMessage) {
  try {
    receiptCandidates.value = {
      ...receiptCandidates.value,
      [message.id]: await dataBoxApi.receiptCandidates(message.id),
    }
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

async function assignReceipt(inboxMessageId: number, outboxId: number) {
  busyId.value = outboxId
  try {
    const result = await dataBoxApi.matchReceipt(inboxMessageId, outboxId)
    toast.success(result.message)
    lastUpload.value = null
    await loadAll()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function saveCredential() {
  const fromVault = certSource.value === 'vault'
  if (fromVault && !certCredentialId.value) {
    toast.error(t('databox.errors.certificateSelectionRequired'))
    return
  }
  if (!fromVault && !certFile.value) {
    toast.error(t('databox.errors.certificateRequired'))
    return
  }
  saving.value = true
  try {
    const form = new FormData()
    form.append('environment', environment.value)
    form.append('label', certLabel.value)
    form.append('box_id', certBoxId.value)
    // Právě jedna cesta k certifikátu. Poslat obojí by znamenalo dvě kopie
    // klíče, o kterých nikdo neví, která se použije.
    if (fromVault) {
      form.append('credential_id', String(certCredentialId.value))
    } else {
      form.append('certificate', certFile.value as File)
      form.append('certificate_password', certPassword.value)
    }
    await dataBoxApi.saveCredential(form)
    certPassword.value = ''
    certFile.value = null
    if (certFileInput.value) certFileInput.value.value = ''
    toast.success(t('databox.saved'))
    await loadAll()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    saving.value = false
  }
}

async function confirmSend(row: OutboxSubmission) {
  busyId.value = row.id
  try {
    const result = await dataBoxApi.confirm(row.id, environment.value)
    if (result.dispatched) {
      toast.success(t('databox.outbox.sent'))
    } else if (result.row.dispatch_state === 'send_uncertain') {
      toast.error(t('databox.outbox.uncertain'))
    } else {
      toast.error(result.row.last_error_message ?? t('databox.outbox.notSent'))
    }
    await loadAll()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function resolveUncertain(row: OutboxSubmission, access?: IsdsStoredAccess) {
  const isCurrent = access ? resolveAccess.captureScope() : () => true
  busyId.value = row.id
  try {
    const updated = access
      ? await dataBoxApi.resolve(row.id, environment.value, access)
      : await dataBoxApi.resolve(row.id, environment.value)
    if (!isCurrent()) return
    if (updated.dispatch_state !== 'send_uncertain' && updated.dispatch_state !== 'sending') resolveRowId.value = null
    if (updated.dispatch_state === 'sent' || updated.lookup === 'found') {
      toast.success(t('databox.outbox.resolvedSent'))
    } else if (updated.dispatch_state === 'failed') {
      toast.success(t('databox.outbox.resolvedNotSent'))
    } else if (updated.lookup === 'not_found') {
      toast.warning(t(row.artifact_kind === 'payroll_submission'
        ? 'databox.outbox.resolvePayrollNotFoundYet'
        : 'databox.outbox.resolveNotFoundYet'))
    } else {
      toast.error(t('databox.outbox.resolveInconclusive'))
    }
    await loadAll()
  } catch (e) {
    if (isCurrent()) toast.error(apiErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function verifyPayrollNotSent(row: OutboxSubmission) {
  const note = await promptDialog({
    title: t('databox.outbox.verifyPayrollNotSent'),
    message: t('databox.outbox.verifyPayrollNotSentHint'),
    inputLabel: t('databox.outbox.verifyPayrollNotSentNote'),
    confirmLabel: t('databox.outbox.verifyPayrollNotSent'),
  })
  if (note === null) return
  busyId.value = row.id
  try {
    await dataBoxApi.verifyPayrollNotSent(row.id, row.environment, row.row_version, note)
    toast.success(t('databox.outbox.resolvedNotSent'))
    await loadAll()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function cancelSubmission(row: OutboxSubmission) {
  busyId.value = row.id
  try {
    await dataBoxApi.cancel(row.id)
    await loadAll()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

/**
 * Zrušená zpráva, kterou lze smazat nadobro.
 *
 * `deletable` posílá server jen u zrušených řádků a jen když prošly celou
 * kontrolou stop po odeslání. UI si to nedopočítává — jinak by tlačítko
 * svítilo i tam, kde by mazání skončilo chybou.
 *
 * Oprávnění se tu neřeší zvlášť, stejně jako u sousedních akcí: na celou
 * obrazovku pustí router jen `settings.signing` se zápisem
 * (`admin-databox` v `router/index.ts`) a server si totéž ověřuje znovu
 * (`AccessLevel::WRITE` v `SubmissionOutboxAction::guard()`).
 */
function canDeleteSubmission(row: OutboxSubmission): boolean {
  return row.dispatch_state === 'cancelled' && row.deletable === true
}

/**
 * Kam se podívat na podání, které zrušením odchozí zprávy NEZMIZELO.
 *
 * Mzdová podání čekají ve frontě „K odeslání", daňová v archivu EPO podání.
 * `null` = podklad neznáme (dokument, smazaný artefakt), a pak se odkaz
 * nenabízí — slepý odkaz je horší než žádný.
 */
function sourceObligationLink(row: OutboxSubmission): string | null {
  if (row.source_obligation?.pending !== true) return null
  return row.source_obligation.kind === 'payroll_submission'
    ? (!auth.payrollModuleDisabled ? '/payroll/submissions/queue' : null)
    : '/reports/submissions'
}

/** Věta „proč to smazat nejde" u zrušené zprávy, která smazat nejde. */
function deleteBlockedReason(row: OutboxSubmission): string | null {
  if (row.dispatch_state !== 'cancelled' || row.deletable !== false) return null
  return t(`databox.outbox.deleteBlocked.${row.delete_blocked_reason ?? 'sent'}`)
}

/**
 * Trvalé smazání zrušené zprávy.
 *
 * V otázce stojí agenda, období a spisová značka — bez nich by účetní
 * potvrzovala „něco" a u osmi podání za měsíc se to splete.
 */
async function deleteSubmission(row: OutboxSubmission) {
  if (!canDeleteSubmission(row)) return
  const confirmed = window.confirm(t('databox.outbox.deleteConfirm', {
    agenda: row.agenda_code,
    period: row.source_obligation?.period ?? row.artifact_filename,
    reference: row.correlation_reference,
  }))
  if (!confirmed) return

  busyId.value = row.id
  try {
    await dataBoxApi.remove(row.id)
    toast.success(t('databox.outbox.deleted'))
    await loadAll()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function toggleAttempts(row: OutboxSubmission) {
  if (expanded.value === row.id) {
    expanded.value = null
    return
  }
  expanded.value = row.id
  if (!attempts.value[row.id]) {
    try {
      attempts.value[row.id] = await dataBoxApi.attempts(row.id)
    } catch (e) {
      toast.error(apiErrorMessage(e))
    }
  }
}

function clearMobileStatusTimer() {
  if (mobileStatusTimer !== null) clearTimeout(mobileStatusTimer)
  mobileStatusTimer = null
}

function resetInboxAuth() {
  inboxAccess.reset()
  clearMobileStatusTimer()
  mobileFlowToken.value = ''
  mobileStatus.value = ''
  inboxPassword.value = ''
  mobileCommunicationCode.value = ''
  smsFlowToken.value = ''
  smsCode.value = ''
  smsStatus.value = ''
}

function applyMobileProfile(profile: IsdsMobileCredentialProfile) {
  savedMobileCredential.value = profile
  if (inboxAuthMethod.value === 'mobile_key') inboxUsername.value = profile.username ?? ''
  if (receiptsAuthMethod.value === 'mobile_key') receiptsUsername.value = profile.username ?? ''
}

async function forgetMobileCredential() {
  saving.value = true
  try {
    await dataBoxApi.deleteMobileKeyProfile(environment.value)
    savedMobileCredential.value = { saved: false, username: null, environment: environment.value }
    rememberMobileCredential.value = false
    inboxUsername.value = ''
    mobileCommunicationCode.value = ''
    toast.success(t('databox.inbox.mobileCredentialDeleted'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    saving.value = false
  }
}

async function finishInboxPoll(result: InboxPollResult) {
  const attached = result.receipts?.attached ?? 0
  const receipts = attached > 0 ? ` ${t('databox.outbox.receiptsBatch.done', { attached })}` : ''
  if (result.failed > 0 || result.error) {
    toast.warning(t('databox.inbox.polledWithErrors', { stored: result.stored, failed: result.failed }) + receipts)
  } else {
    toast.success(t('databox.inbox.polled', { count: result.stored }) + receipts)
  }
  inboxAcknowledged.value = false
  resetInboxAuth()
  await loadAll()
}

// ── Soubor, který podání odesílá ─────────────────────────────────────────────
// Návod u ručního odeslání říká „přiložte soubor", takže musí jít stáhnout
// přímo odsud. Hledat ho v dokumentech znamená riziko, že se přiloží jiný
// (jiný měsíc, starší běh) a spisová značka pak odkazuje na něco jiného,
// než co ve schránce skutečně leží.
const downloadingArtifact = ref<number | null>(null)

async function downloadArtifact(row: OutboxSubmission, companion = false) {
  if (downloadingArtifact.value !== null) return
  downloadingArtifact.value = row.id
  try {
    await (companion && row.companion_filename
      ? dataBoxApi.downloadArtifact(row.id, row.companion_filename, true)
      : dataBoxApi.downloadArtifact(row.id, row.artifact_filename))
  } catch (e) {
    // Server odmítne vydat soubor, který se od zařazení do fronty změnil.
    // Tuhle hlášku je potřeba ukázat doslova — je to věcný důvod, ne porucha.
    toast.error(apiErrorMessage(e))
  } finally {
    downloadingArtifact.value = null
  }
}

// ── Odeslání datovkou ──────────────────────────────────────────────────────
// Rozbaluje společný výběr cest odeslání (IsdsSendMethods). Ten samý nabízí
// i daňová a mzdová podání, takže se způsoby odeslání nerozejdou.
const sendOpenFor = ref<number | null>(null)

function toggleSend(row: OutboxSubmission) {
  sendOpenFor.value = sendOpenFor.value === row.id ? null : row.id
}

async function onOutboxSent(dispatched: boolean) {
  if (!dispatched) return
  sendOpenFor.value = null
  toast.success(t('databox.outbox.sent'))
  await loadAll()
}

// ── Hromadné stažení dodejek ────────────────────────────────────────────────
// Vlastní stav, ne sdílený s vyzvedáváním schránky: obojí se dá rozdělat
// najednou a sdílený formulář by jedno druhému přepsal rozepsané přihlášení.
const receiptsAuthMethod = ref<InboxAuthMethod>('mobile_key')
const receiptsAccess = useIsdsSavedAccess(
  () => environment.value,
  'receipts',
  () => tab.value === 'outbox' && receiptsAwaiting.value.length > 0,
)
const canUseReceiptsSavedAccess = receiptsAccess.canUseSelected
receiptsAccess.preferSaved(() => { if (receiptsAuthMethod.value === 'mobile_key') receiptsAuthMethod.value = 'saved' })
const receiptsAuthMethods = computed(() => inboxMethods(receiptsAccess.state.choices.length > 0 || receiptsAuthMethod.value === 'saved'))
const receiptRowId = ref<number | null>(null)
const receiptRowAccess = useIsdsSavedAccess(
  () => environment.value, 'receipts', () => tab.value === 'outbox' && receiptRowId.value !== null,
)
const canUseReceiptRowAccess = receiptRowAccess.canUseSelected
const resolveRowId = ref<number | null>(null)
const resolveAccess = useIsdsSavedAccess(
  () => environment.value, 'send', () => tab.value === 'outbox' && resolveRowId.value !== null,
)
const canUseResolveAccess = resolveAccess.canUseSelected

function toggleReceiptRow(id: number) {
  receiptRowAccess.reset()
  receiptRowId.value = receiptRowId.value === id ? null : id
}

function toggleResolve(row: OutboxSubmission) {
  // Známé číslo zprávy server jen dopíše, přístup do schránky k tomu nepotřebuje.
  if (!row.isds_sender_box_id || row.external_message_id) {
    void resolveUncertain(row)
    return
  }
  resolveAccess.reset()
  resolveRowId.value = resolveRowId.value === row.id ? null : row.id
}

function resolveWithSavedAccess(row: OutboxSubmission) {
  const selected = resolveAccess.selected.value
  if (!canUseResolveAccess.value || !selected || selected.box_id !== row.isds_sender_box_id) return
  void resolveUncertain(row, { access_id: selected.id, authorized: true })
}

async function fetchReceiptWithSavedAccess(row: OutboxSubmission) {
  const selected = receiptRowAccess.selected.value
  if (!canUseReceiptRowAccess.value || !selected || (row.isds_sender_box_id && row.isds_sender_box_id !== selected.box_id)) return
  const isCurrent = receiptRowAccess.captureScope()
  busyId.value = row.id
  try {
    const result = await dataBoxApi.downloadReceipt(row.id, environment.value, { access_id: selected.id, authorized: true })
    if (!isCurrent()) return
    toast.success(result.message)
    receiptRowId.value = null
    await loadAll()
  } catch (error) {
    if (isCurrent()) toast.error(apiErrorMessage(error))
  } finally {
    busyId.value = null
  }
}

const receiptsUsername = ref('')
const receiptsPassword = ref('')
const receiptsCommunicationCode = ref('')
const receiptsFlowToken = ref('')
const receiptsSmsFlowToken = ref('')
const receiptsSmsCode = ref('')
const receiptsStatus = ref('')
const receiptsBusy = ref(false)
const receiptsResult = ref<ReceiptBatchResult | null>(null)
let receiptsTimer: ReturnType<typeof setTimeout> | null = null

function clearReceiptsTimer() {
  if (receiptsTimer !== null) clearTimeout(receiptsTimer)
  receiptsTimer = null
}

function resetReceiptsAuth() {
  receiptsAccess.reset()
  clearReceiptsTimer()
  receiptsFlowToken.value = ''
  receiptsSmsFlowToken.value = ''
  receiptsSmsCode.value = ''
  receiptsPassword.value = ''
  receiptsCommunicationCode.value = ''
  receiptsStatus.value = ''
}

/**
 * Dokončená dávka: tři počty schválně zvlášť. „ISDS dodejku ještě nemá" není
 * chyba, jen zpráva zatím nebyla doručena — sloučit to se selháním dotazu by
 * účetní posílalo hledat závadu tam, kde žádná není.
 */
function finishReceiptsBatch(result: ReceiptBatchResult) {
  resetReceiptsAuth()
  receiptsResult.value = result
  if (result.failed > 0) {
    toast.warning(t('databox.outbox.receiptsBatch.doneWithFailures', {
      attached: result.attached,
      failed: result.failed,
    }))
  } else if (result.attached > 0) {
    toast.success(t('databox.outbox.receiptsBatch.done', { attached: result.attached }))
  } else {
    toast.info(t('databox.outbox.receiptsBatch.nothingYet'))
  }
}

async function pollReceiptsMobileKey() {
  if (receiptsFlowToken.value === '') return
  try {
    const status = await dataBoxApi.downloadReceiptsBatchWithMobileKey(
      receiptsFlowToken.value,
      environment.value,
    )
    receiptsStatus.value = status.description
    if (status.result) {
      finishReceiptsBatch(status.result)
      await loadAll()
      return
    }
    receiptsTimer = setTimeout(() => { void pollReceiptsMobileKey() }, 2000)
  } catch (e) {
    // Vypršelou relaci neobnovujeme sami — nová by nebyla ta, kterou člověk
    // schválil. Uživatel ji musí potvrdit znovu vědomě.
    clearReceiptsTimer()
    receiptsFlowToken.value = ''
    toast.error(apiErrorMessage(e))
  }
}

async function downloadReceiptsBatch() {
  if (receiptsBusy.value) return
  const useSavedAccess = receiptsAuthMethod.value === 'saved'
  const isCurrent = receiptsAccess.captureScope()
  receiptsBusy.value = true
  receiptsResult.value = null
  try {
    if (receiptsAuthMethod.value === 'certificate') {
      if (!currentCredential.value) {
        toast.error(t('databox.inbox.certificateMissing'))
        return
      }
      finishReceiptsBatch(await dataBoxApi.downloadReceiptsBatch(environment.value))
      await loadAll()
      return
    }
    if (!useSavedAccess && receiptsUsername.value.trim() === '') {
      toast.error(t('databox.inbox.usernameRequired'))
      return
    }
    if (receiptsAuthMethod.value === 'password' || useSavedAccess) {
      if (!useSavedAccess && receiptsPassword.value === '') {
        toast.error(t('databox.inbox.passwordRequired'))
        return
      }
      const access = await receiptsAccess.credentials(useSavedAccess, receiptsUsername.value, receiptsPassword.value)
      if (!access || !isCurrent()) return
      const result = await dataBoxApi.downloadReceiptsBatchWithPassword(environment.value, access)
      if (!isCurrent()) return
      finishReceiptsBatch(result)
      await loadAll()
      return
    }
    if (receiptsAuthMethod.value === 'sms') {
      if (receiptsSmsFlowToken.value === '') {
        if (receiptsPassword.value === '') {
          toast.error(t('databox.inbox.passwordRequired'))
          return
        }
        const start = await dataBoxApi.startReceiptsBatchSms(
          environment.value,
          receiptsUsername.value,
          receiptsPassword.value,
        )
        receiptsSmsFlowToken.value = start.flow_token
        receiptsStatus.value = start.description
        receiptsPassword.value = ''
        return
      }
      if (receiptsSmsCode.value.trim() === '') {
        toast.error(t('databox.inbox.smsCodeRequired'))
        return
      }
      finishReceiptsBatch(await dataBoxApi.completeReceiptsBatchSms(
        environment.value,
        receiptsSmsFlowToken.value,
        receiptsSmsCode.value,
      ))
      await loadAll()
      return
    }
    const useSaved = savedMobileCredential.value?.saved === true
      && savedMobileCredential.value.username === receiptsUsername.value.trim()
      && receiptsCommunicationCode.value === ''
    if (!useSaved && receiptsCommunicationCode.value === '') {
      toast.error(t('databox.inbox.communicationCodeRequired'))
      return
    }
    const start = await dataBoxApi.startMobileKeyOutboxBatch(
      environment.value,
      receiptsUsername.value,
      useSaved ? '' : receiptsCommunicationCode.value,
      useSaved,
    )
    receiptsFlowToken.value = start.flow_token
    receiptsStatus.value = start.description
    // Kód se v paměti nedrží déle, než je potřeba k jeho odeslání.
    receiptsCommunicationCode.value = ''
    receiptsTimer = setTimeout(() => { void pollReceiptsMobileKey() }, 1500)
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    receiptsPassword.value = ''
    receiptsAccess.state.confirmed = false
    receiptsBusy.value = false
  }
}

async function pollMobileKeyStatus() {
  if (mobileFlowToken.value === '') return
  try {
    const status = await dataBoxApi.mobileKeyInboxStatus(mobileFlowToken.value, environment.value)
    mobileStatus.value = status.description
    if (status.state === 2 && status.result) {
      await finishInboxPoll(status.result)
      return
    }
    mobileStatusTimer = setTimeout(() => { void pollMobileKeyStatus() }, 2000)
  } catch (e) {
    clearMobileStatusTimer()
    mobileFlowToken.value = ''
    toast.error(apiErrorMessage(e))
  }
}

async function pollInbox() {
  if (saving.value) return
  const useSavedAccess = inboxAuthMethod.value === 'saved'
  const isCurrent = inboxAccess.captureScope()
  if (!inboxAcknowledged.value) {
    toast.error(t('databox.polling.ackRequired'))
    return
  }
  saving.value = true
  try {
    if (inboxAuthMethod.value === 'certificate') {
      if (!currentCredential.value) {
        toast.error(t('databox.inbox.certificateMissing'))
        return
      }
      await finishInboxPoll(await dataBoxApi.pollInbox(environment.value))
      return
    }
    if (!useSavedAccess && inboxUsername.value.trim() === '') {
      toast.error(t('databox.inbox.usernameRequired'))
      return
    }
    if (inboxAuthMethod.value === 'password' || useSavedAccess) {
      if (!useSavedAccess && inboxPassword.value === '') {
        toast.error(t('databox.inbox.passwordRequired'))
        return
      }
      const access = await inboxAccess.credentials(useSavedAccess, inboxUsername.value, inboxPassword.value)
      if (!access || !isCurrent()) return
      const result = await dataBoxApi.pollInboxWithPassword(environment.value, access)
      if (isCurrent()) await finishInboxPoll(result)
      return
    }
    if (inboxAuthMethod.value === 'sms') {
      if (smsFlowToken.value === '') {
        if (inboxPassword.value === '') {
          toast.error(t('databox.inbox.passwordRequired'))
          return
        }
        const start = await dataBoxApi.startSmsInbox(
          environment.value,
          inboxUsername.value,
          inboxPassword.value,
        )
        smsFlowToken.value = start.flow_token
        smsStatus.value = start.description
        inboxPassword.value = ''
        return
      }
      if (smsCode.value.trim() === '') {
        toast.error(t('databox.inbox.smsCodeRequired'))
        return
      }
      await finishInboxPoll(await dataBoxApi.completeSmsInbox(smsFlowToken.value, smsCode.value, environment.value))
      return
    }
    const useSaved = savedMobileCredential.value?.saved === true
      && savedMobileCredential.value.username === inboxUsername.value.trim()
      && mobileCommunicationCode.value === ''
    if (!useSaved && mobileCommunicationCode.value === '') {
      toast.error(t('databox.inbox.communicationCodeRequired'))
      return
    }
    const start = await dataBoxApi.startMobileKeyInbox(
      environment.value,
      inboxUsername.value,
      useSaved ? '' : mobileCommunicationCode.value,
      useSaved,
    )
    if (!useSaved && rememberMobileCredential.value) {
      savedMobileCredential.value = await dataBoxApi.saveMobileKeyProfile(
        environment.value,
        inboxUsername.value,
        mobileCommunicationCode.value,
      )
    }
    mobileFlowToken.value = start.flow_token
    mobileStatus.value = start.description
    mobileCommunicationCode.value = ''
    mobileStatusTimer = setTimeout(() => { void pollMobileKeyStatus() }, 1500)
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    inboxPassword.value = ''
    inboxAccess.state.confirmed = false
    saving.value = false
  }
}

watch(inboxAuthMethod, next => {
  resetInboxAuth()
  inboxAcknowledged.value = false
  rememberMobileCredential.value = false
  inboxUsername.value = next === 'mobile_key' ? savedMobileCredential.value?.username ?? '' : ''
}, { flush: 'sync' })

watch(receiptsAuthMethod, next => {
  resetReceiptsAuth()
  receiptsUsername.value = next === 'mobile_key' ? savedMobileCredential.value?.username ?? '' : ''
}, { flush: 'sync' })

watch(inboxAccess.scope, () => {
  resetInboxAuth()
  resetReceiptsAuth()
  savedMobileCredential.value = null
  inboxAuthMethod.value = 'mobile_key'
  receiptsAuthMethod.value = 'mobile_key'
  inboxUsername.value = ''
  receiptsUsername.value = ''
  receiptsResult.value = null
  rememberMobileCredential.value = false
  inboxAcknowledged.value = false
}, { flush: 'sync' })

async function changeEnvironment() {
  await loadAll()
}

async function saveRecipient() {
  saving.value = true
  try {
    await dataBoxApi.saveRecipient({
      code: recipientCode.value,
      name: recipientName.value,
      business_id: recipientBusinessId.value.trim() || null,
      address: recipientAddress.value.trim() || null,
      kind: recipientKind.value,
      isds_box_id: recipientBoxId.value.trim() || null,
      source_url: recipientSource.value.trim() || null,
      is_active: true,
    })
    resetRecipientForm()
    toast.success(t('databox.saved'))
    await loadAll()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    saving.value = false
  }
}

async function deleteRecipient(row: SubmissionRecipient) {
  busyId.value = row.id
  try {
    await dataBoxApi.deleteRecipient(row.id)
    await loadAll()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

// ── Odesílací brána ISDS ─────────────────────────────────────────────────────
// Zpráva neodchází ze serveru: připravíme koncept, uživatel ho schválí přímo
// v datové schránce. Mezi tím jsou dvě přesměrování prohlížeče, takže tahle
// obrazovka je zároveň návratovou adresou registrace brány.

/**
 * Je brána pro tohle prostředí zaregistrovaná a zapnutá?
 *
 * `null` znamená „nevíme" — typicky proto, že uživatel nemá právo
 * `settings.signing` a výpis registrací mu vrátí 403. Nevědomost se nesmí
 * vydávat za „brána není", takže tlačítko se v takovém případě nenabízí
 * a ruční cesta zůstává beze změny.
 */
const gatewayCapabilities = ref<IsdsGatewayCapability[] | null>(null)
const gatewayNotice = ref<{ state: GatewaySessionState; message: string; messageId: string | null } | null>(null)

const gatewayAvailable = computed(() =>
  (gatewayCapabilities.value ?? []).some(r => r.environment === environment.value && r.available),
)

const tabIcons = {
  access: 'key',
  outbox: 'paperPlane',
  inbox: 'inbox',
  notices: 'bell',
  recipients: 'user',
} as const
const tabs: Tab[] = ['access', 'outbox', 'inbox', 'notices', 'recipients']

async function loadGatewayRegistrations() {
  try {
    gatewayCapabilities.value = await dataBoxApi.gatewayCapabilities()
  } catch {
    gatewayCapabilities.value = null
  }
}

function editRecipient(row: SubmissionRecipient) {
  recipientCode.value = row.code
  recipientCodeSlug.init(row.code)
  recipientCodeSlug.markManual(row.code)
  recipientName.value = row.name
  recipientBusinessId.value = row.business_id ?? ''
  recipientAddress.value = row.address ?? ''
  recipientKind.value = row.kind
  recipientBoxId.value = row.isds_box_id ?? ''
  recipientSource.value = row.source_url ?? ''
  recipientEditing.value = true
  recipientEditingDefault.value = row.is_system
}

function resetRecipientForm() {
  recipientCode.value = ''
  recipientCodeSlug.init('')
  recipientName.value = ''
  recipientBusinessId.value = ''
  recipientAddress.value = ''
  recipientKind.value = 'tax_office'
  recipientBoxId.value = ''
  recipientSource.value = ''
  recipientEditing.value = false
  recipientEditingDefault.value = false
}

/**
 * Návrat z ISDS. Volá se pro obě fáze; která to je, ví server ze stavu relace.
 *
 * Parametry se z adresy odstraní hned po přečtení — `sessionId` je jednorázové
 * a obnovení stránky s ním v adrese by skončilo `SESSION_NOT_FOUND`.
 */
async function handleGatewayReturn(): Promise<boolean> {
  const url = pageLocation(route)
  const params = url.searchParams
  const appToken = params.get('appToken') ?? ''
  const sessionId = params.get('sessionId') ?? ''
  if (appToken === '' || sessionId === '') return false

  params.delete('appToken')
  params.delete('sessionId')
  replacePageLocation(router, url)

  tab.value = 'outbox'
  try {
    let result
    try {
      result = await dataBoxApi.gatewayComplete(appToken, sessionId)
    } catch (exception) {
      // Mzdová role nespravuje globální certifikát brány. Vrací-li obecný
      // callback jen 403, dokončí vlastní relaci pod payroll.submissions.
      if (auth.payrollModuleDisabled || !isAxiosError(exception) || exception.response?.status !== 403) throw exception
      result = await dataBoxApi.gatewayCompletePayroll(appToken, sessionId)
    }
    if (result.redirect_url) {
      // Koncept leží v datové schránce. Uživatel ho jde zkontrolovat
      // a schválit — teprve tím zpráva odejde.
      gatewayNotice.value = { state: result.state, message: result.message, messageId: null }
      navigateFullPage(result.redirect_url)

      return true
    }
    gatewayNotice.value = {
      state: result.state,
      message: result.message,
      messageId: result.external_message_id,
    }
    if (result.state === 'approved') toast.success(result.message)
    else if (result.state === 'rejected') toast.info(result.message)
    else toast.error(result.message)
  } catch (e) {
    const message = apiErrorMessage(e)
    // ⚠️ Nevědomost se nesmí ztratit v toastu. Zůstává na obrazovce, protože
    // z ní plyne pokyn „neodesílejte znovu, dokud si to neověříte".
    gatewayNotice.value = { state: 'uncertain', message, messageId: null }
    toast.error(message)
  }

  return true
}

async function locateIncomeTaxMessage(id: number) {
  const scope = inboxAccess.scope.value
  const initialPage = outbox.value
  let first = 1
  let last = Math.ceil(outboxTotal.value / outboxPageSize) - 1
  while (first <= last) {
    const pageIndex = Math.floor((first + last) / 2)
    const offset = pageIndex * outboxPageSize
    const page = await dataBoxApi.outbox(environment.value, outboxPageSize, offset, null, null)
    if (scope !== inboxAccess.scope.value || outbox.value !== initialPage || outboxYear.value || outboxMonth.value) return
    if (page.items.some(row => row.id === id)) {
      outbox.value = page.items
      outboxOffset.value = offset
      outboxTotal.value = page.total
      return
    }
    if (!page.items.length || page.items[0].id < id) last = pageIndex - 1
    else first = pageIndex + 1
  }
  toast.info(t('databox.outbox.notFound'))
}

onMounted(async () => {
  const params = pageLocation(route).searchParams
  const requestedTab = params.get('tab') ?? (inboxFromUrl ? 'inbox' : null)
  if (requestedTab && ['access', 'outbox', 'inbox', 'notices', 'recipients'].includes(requestedTab)) {
    tab.value = requestedTab as Tab
  }
  const requestedOutbox = Number(params.get('outbox'))
  if (Number.isInteger(requestedOutbox) && requestedOutbox > 0) {
    focusOutboxId.value = requestedOutbox
    focusIncomeTax = params.get('income_tax') === '1'
  }
  await loadGatewayRegistrations()
  const returning = await handleGatewayReturn()
  // Při odchodu na schvalovací obrazovku se stránka stejně opouští — načítat
  // zbytek by bylo zbytečné volání navíc.
  if (!returning || gatewayNotice.value?.state !== 'awaiting_approval') await loadAll()
  // Odkaz na konkrétní podání (z daní nebo mezd) vede k jeho odeslání, ne
  // jen k řádku v seznamu.
  if (focusIncomeTax && !returning && !outbox.value.some(row => row.id === requestedOutbox)) {
    try {
      await locateIncomeTaxMessage(requestedOutbox)
    } catch (e) {
      toast.error(apiErrorMessage(e))
    }
  }
  const focused = outbox.value.find(row => row.id === focusOutboxId.value)
  if (focused && focusIncomeTax && focused.sent_at_required && canMarkSent(focused)) startMarkSent(focused)
  if (focused && focusIncomeTax) {
    await nextTick()
    document.querySelector('[data-test="outbox-focused"]')?.scrollIntoView?.({ block: 'center' })
  }
  if (focused && primaryAction(focused) === 'send') sendOpenFor.value = focused.id
  // Bez výslovné záložky v adrese se otevřou Odchozí podání, když v nich něco
  // čeká na odeslání nebo na doručenku — to je důvod, proč sem účetní jde.
  if (!requestedTab && !returning && outboxNeedsAttention.value) tab.value = 'outbox'
})

const outboxNeedsAttention = computed(() => outbox.value.some(row =>
  row.sent_at_required || ['ready', 'sending', 'send_uncertain'].includes(String(row.dispatch_state))
  || (String(row.dispatch_state) === 'sent' && row.receipt_document_id === null),
))

onUnmounted(clearMobileStatusTimer)
onUnmounted(clearReceiptsTimer)

/*
 * Tichá obnova po změně v jiném okně: mzdové nebo daňové podání odeslané
 * jinde přidá zprávu do odchozích, doručenka do příchozích. Obnovují se jen
 * seznamy, ne přístup ani nastavení, takže rozepsané přihlášení zůstane.
 * Během odesílání a jiných akcí se čeká, ať se řádek nepřepíše pod rukama.
 */
async function refreshLists() {
  const [out, inb, unmatched] = await Promise.all([
    dataBoxApi.outbox(environment.value, outboxPageSize, outboxOffset.value, outboxYear.value, outboxMonth.value),
    dataBoxApi.browseInbox(environment.value, inboxBrowseParams()),
    dataBoxApi.unmatchedReceipts(environment.value).catch(() => [] as InboxMessage[]),
  ])
  outbox.value = out.items
  outboxTotal.value = out.total
  outboxYears.value = out.years ?? []
  applyInboxResult(inb)
  unmatchedReceipts.value = unmatched
  await loadNotices()
}

useWindowRefresh(refreshLists, () => !loading.value && !saving.value && !inboxLoading.value
  && !receiptsBusy.value && !assignBusy.value && busyId.value === null && sendOpenFor.value === null && markSentFor.value === null)
</script>

<template>
  <div class="space-y-6">
    <header class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-xl font-semibold text-neutral-900">{{ t('databox.title') }}</h1>
        <p class="max-w-4xl text-sm text-neutral-500">{{ t('databox.subtitle') }}</p>
        <p class="mt-1 text-sm font-medium text-primary-700">
          {{ t('databox.companyScope', { company: supplierStore.currentSupplier?.company_name ?? '—' }) }}
        </p>
        <!--
          Tři odstavce pod sebou nikdo nečetl. Podstatné (čí schránka to je)
          zůstalo nahoře, zbytek je na vyžádání. Daňová podání z aplikace
          odcházejí přes EPO, ne datovkou — podtitul to dřív tvrdil obráceně.
        -->
        <details class="mt-2 max-w-4xl text-sm">
          <summary class="cursor-pointer text-primary-700 hover:underline">{{ t('databox.howItWorks') }}</summary>
          <p class="mt-2 text-neutral-500">{{ t('databox.taxNote') }}</p>
          <p class="mt-2 text-neutral-500">
            {{ t('databox.gatewayLink') }}
            <RouterLink to="/admin/isds-gateway" class="font-medium text-primary-700 underline">
              {{ t('databox.gatewayLinkAction') }}
            </RouterLink>
          </p>
        </details>
      </div>
      <EnvironmentSwitch
        v-model="environment"
        :production-label="t('databox.env.production')"
        :test-label="t('databox.env.test')"
        @update:model-value="changeEnvironment"
      />
    </header>

    <nav class="flex flex-wrap gap-2 border-b border-neutral-200">
      <button
        v-for="key in tabs"
        :key="key"
        type="button"
        class="inline-flex items-center gap-1.5 cursor-pointer whitespace-nowrap px-3 py-2 text-sm font-medium border-b-2 -mb-px"
        :class="tab === key
          ? 'border-primary-600 text-primary-700 dark:text-primary-300'
          : 'border-transparent text-neutral-500 hover:text-neutral-700'"
        @click="tab = key"
      >
        <TabIcon :name="tabIcons[key]" />
        {{ t(`databox.tabs.${key}`) }}
        <span
          v-if="key === 'notices' && noticesNeedingAttention > 0"
          class="ml-1 rounded-full bg-warning-100 px-1.5 py-0.5 text-xs text-warning-800 dark:bg-warning-900/40 dark:text-warning-200"
        >{{ noticesNeedingAttention }}</span>
      </button>
    </nav>

    <!-- ─────────────── Přístup ─────────────── -->
    <section v-if="tab === 'access'" class="space-y-5">
      <!-- Karty se dřív dělily podle toho, KDE je co uložené (brána, certifikát,
           příchozí zprávy), takže z nich nešlo poznat, kterou uživatel potřebuje.
           Teď se dělí podle toho, co chce udělat: přihlásit se ke schránce (platí
           pro oba směry), nebo použít náhradní cestu přes bránu provozovatele. -->
      <div class="grid gap-4 lg:grid-cols-2">
        <article class="rounded-lg border border-primary-500/40 bg-primary-50 p-4 shadow-sm">
          <div class="flex flex-wrap items-start justify-between gap-2">
            <h2 class="font-medium text-neutral-900">{{ t('databox.access.loginTitle') }}</h2>
            <span class="rounded-full bg-success-50 px-2 py-0.5 text-xs font-medium text-success-700">
              {{ t('databox.access.recommended') }}
            </span>
          </div>
          <p class="mt-2 text-sm text-neutral-600">{{ t('databox.access.loginDescription') }}</p>
          <dl class="mt-3 space-y-2.5 text-sm">
            <div v-for="method in ['MobileKey', 'Password', 'Certificate']" :key="method">
              <dt class="font-medium text-neutral-900">{{ t(`databox.access.login${method}Term`) }}</dt>
              <dd class="text-neutral-600">{{ t(`databox.access.login${method}Text`) }}</dd>
            </div>
          </dl>
          <details class="mt-3 text-xs">
            <summary class="cursor-pointer text-primary-700 hover:underline">{{ t('databox.access.whatIsStored') }}</summary>
            <p class="mt-2 text-neutral-500">{{ t('databox.access.loginBoundary') }}</p>
          </details>
          <IsdsAccessSetup :environment="environment" @mobile-profile="applyMobileProfile" />
          <RouterLink
            v-if="auth.user?.is_superadmin"
            to="/admin/access-credentials"
            class="mt-3 inline-block text-sm text-primary-700 hover:underline"
          >{{ t('databox.accessSetup.shareLink') }}</RouterLink>
        </article>

        <article class="rounded-lg border border-neutral-200 bg-surface p-4 shadow-sm">
          <h2 class="font-medium text-neutral-900">{{ t('databox.access.gatewayTitle') }}</h2>
          <p class="mt-2 text-sm text-neutral-600">{{ t('databox.access.gatewayDescription') }}</p>
          <p class="mt-3 text-sm text-neutral-700">{{ t('databox.gateway.methodsByIsds') }}</p>
          <details class="mt-3 text-xs">
            <summary class="cursor-pointer text-primary-700 hover:underline">{{ t('databox.access.whatGoesThrough') }}</summary>
            <p class="mt-2 text-neutral-500">{{ t('databox.access.gatewayBoundary') }}</p>
          </details>
          <div class="mt-3 flex items-center gap-2 text-sm">
            <span class="h-2.5 w-2.5 rounded-full" :class="gatewayAvailable ? 'bg-success-500' : 'bg-warning-500'" />
            <span>{{ gatewayAvailable ? t('databox.access.gatewayAvailable') : t('databox.access.gatewayUnavailable') }}</span>
          </div>
        </article>
      </div>

      <div class="rounded-lg border border-neutral-200 bg-surface p-4 shadow-sm">
        <h2 class="mb-1 font-medium text-neutral-900">{{ t('databox.access.certificateSettings') }}</h2>
        <p class="mb-4 text-sm text-neutral-500">{{ t('databox.access.certificateOnly') }}</p>

        <div v-if="currentCredential" class="mb-4 flex flex-wrap items-start justify-between gap-3 rounded-md bg-neutral-50 p-3 text-sm">
          <div class="min-w-0">
            <div class="font-medium">{{ currentCredential.label }}</div>
            <div class="text-neutral-500">
              {{ t('databox.access.boxId') }}: <code>{{ currentCredential.box_id }}</code>
            </div>
            <div v-if="currentCredential.credential_label" class="text-neutral-500">
              {{ t('databox.access.sharedCertificateInUse', { label: currentCredential.credential_label }) }}
            </div>
            <div v-if="currentCredential.certificate_valid_to" class="text-neutral-500">
              {{ t('databox.access.validTo') }}: {{ currentCredential.certificate_valid_to }}
            </div>
            <!--
              Odkaz do prázdna se musí ozvat tady, ne až z odmítnutého podání:
              vazba je schválně jen index, protože trezor maže měkce.
            -->
            <div v-if="currentCredential.credential_missing" class="mt-1 font-medium text-danger-600">
              {{ t('databox.access.sharedCertificateMissing') }}
            </div>
          </div>
          <!--
            Smazání uloženého přístupu. Endpoint existoval od začátku, jen na něj
            nevedlo tlačítko — špatně nahraný certifikát nebo cizí ID schránky
            se pak nedaly odstranit, jen přepsat, a nikdo to nepoznal.
          -->
          <button
            type="button"
            :class="btnOutline('danger')"
            :disabled="deletingCredential"
            data-test="databox-delete-credential"
            @click="removeCredential"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
            {{ t('databox.access.deleteCredential') }}
          </button>
        </div>

        <div class="grid gap-3 sm:grid-cols-2">
          <label class="block">
            <span class="text-sm font-medium">{{ t('databox.access.label') }}</span>
            <input v-model="certLabel" type="text" class="form-input mt-1 w-full" />
          </label>
          <label class="block">
            <span class="text-sm font-medium">{{ t('databox.access.boxId') }}</span>
            <input v-model="certBoxId" type="text" maxlength="7" class="form-input mt-1 w-full" />
          </label>
        </div>

        <!--
          Odkud se certifikát vezme. Výběr z trezoru je první, protože je to
          ta cesta, která nevyrábí druhou kopii klíče ani druhou platnost.
        -->
        <fieldset class="mt-4">
          <legend class="text-sm font-medium">{{ t('databox.access.certificateSource') }}</legend>
          <p class="mt-1 text-xs text-neutral-500">{{ t('databox.access.certificateSourceHint') }}</p>
          <div class="mt-2 flex flex-wrap gap-4 text-sm">
            <label class="flex items-center gap-2">
              <input
                v-model="certSource"
                type="radio"
                value="vault"
                :disabled="sharedCertificates.length === 0"
                data-test="databox-cert-source-vault"
              />
              <span>{{ t('databox.access.certificateFromVault') }}</span>
            </label>
            <label class="flex items-center gap-2">
              <input v-model="certSource" type="radio" value="file" data-test="databox-cert-source-file" />
              <span>{{ t('databox.access.certificateFromFile') }}</span>
            </label>
          </div>
          <p
            v-if="sharedCertificates.length === 0"
            class="mt-2 text-xs text-warning-700"
            data-test="databox-shared-certificate-unavailable"
          >
            {{ t('databox.access.sharedCertificateEmpty') }}
          </p>
        </fieldset>

        <div v-if="certSource === 'vault'" class="mt-3 grid gap-3 sm:grid-cols-2">
          <label class="block sm:col-span-2">
            <span class="text-sm font-medium">{{ t('databox.access.sharedCertificate') }}</span>
            <select
              v-model.number="certCredentialId"
              class="form-select mt-1 w-full"
              data-test="databox-shared-certificate"
            >
              <option :value="null">{{ t('databox.access.sharedCertificatePlaceholder') }}</option>
              <option v-for="item in sharedCertificates" :key="item.id" :value="item.id">
                {{ sharedCertificateOptionLabel(item) }}
              </option>
            </select>
          </label>
          <div
            v-if="selectedSharedCertificate"
            class="text-xs text-neutral-500 sm:col-span-2"
            data-test="databox-shared-certificate-detail"
          >
            <div v-if="selectedSharedCertificate.subject">
              {{ t('databox.access.sharedCertificateSubject') }}: {{ selectedSharedCertificate.subject }}
            </div>
            <div v-if="selectedSharedCertificate.fingerprint">
              {{ t('databox.access.sharedCertificateFingerprint') }}: <code>{{ selectedSharedCertificate.fingerprint }}</code>
            </div>
            <div :class="selectedSharedCertificate.expired ? 'font-medium text-danger-600' : ''">
              {{ t('databox.access.validTo') }}: {{ selectedSharedCertificate.valid_to ?? '—' }}
              <span v-if="selectedSharedCertificate.expired">· {{ t('databox.access.sharedCertificateExpired') }}</span>
            </div>
          </div>
        </div>

        <div v-else class="mt-3 grid gap-3 sm:grid-cols-2">
          <label class="block">
            <span class="text-sm font-medium">{{ t('databox.access.certificate') }}</span>
            <input
              ref="certFileInput"
              type="file"
              accept=".pfx,.p12"
              class="form-input mt-1 w-full"
              @change="certFile = ($event.target as HTMLInputElement).files?.[0] ?? null"
            />
          </label>
          <label class="block">
            <span class="text-sm font-medium">{{ t('databox.access.certificatePassword') }}</span>
            <input v-model="certPassword" type="password" autocomplete="new-password" class="form-input mt-1 w-full" />
          </label>
        </div>

        <div class="mt-4 flex justify-end">
          <button type="button" :class="btnFilled('primary')" :disabled="saving" data-test="databox-save-credential" @click="saveCredential">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" />
            </svg>
            {{ t('databox.access.saveCertificate') }}
          </button>
        </div>
      </div>

      <!-- Schránku vybírá jen člověk samostatnou akcí; automatický režim není. -->
      <div class="rounded-lg border border-warning-500/50 bg-warning-50 p-4">
        <h2 class="mb-1 font-medium">{{ t('databox.polling.title') }}</h2>
        <p class="text-sm">{{ t('databox.polling.explanation') }}</p>
      </div>
    </section>

    <!-- ─────────────── Odchozí ─────────────── -->
    <section v-else-if="tab === 'outbox'" class="space-y-3">
      <!-- Filtruje se podle DATA ZPRÁVY, tedy podle toho, co je ve výpisu vidět. -->
      <PeriodFilterBar
        :year="outboxYear"
        :month="outboxMonth"
        :years="outboxYears"
        :total="outboxTotal"
        @update:year="applyOutboxPeriod({ year: $event })"
        @update:month="applyOutboxPeriod({ month: $event })"
      />
      <!-- Jediný skrytý file input pro celou sekci; cíl určuje uploadTargetId. -->
      <input ref="receiptInput" type="file" accept=".zfo" class="hidden" @change="onReceiptChosen" />

      <!-- Výsledek posledního nahrání, které se nespárovalo samo.
           Prázdno by tady bylo nejhorší možná odpověď: uživatel soubor nahrál
           a musí vidět, co s ním je a co má udělat dál. -->
      <div
        v-if="lastUpload && lastUpload.status !== 'matched'"
        class="rounded-lg border border-warning-500/50 bg-warning-50 p-4 text-sm"
      >
        <div class="font-medium">{{ lastUpload.message }}</div>
        <div class="mt-1 text-xs text-neutral-600">
          {{ t('databox.receipts.messageId') }}: <code>{{ lastUpload.receipt.message_id }}</code>
          <span v-if="lastUpload.receipt.delivered_at">
            · {{ t('databox.receipts.deliveredAt') }}: {{ formatDateTime(lastUpload.receipt.delivered_at) }}
          </span>
        </div>
        <!--
          Kandidáti dávají smysl jen u uložené doručenky. `inbox_message_id`
          je `null` u stavu, kdy dodejka ještě neexistuje — tam se nic
          nepřiřazuje a blok se nekreslí.
        -->
        <div
          v-if="lastUpload.candidates.length && lastUpload.inbox_message_id !== null"
          class="mt-3 space-y-2"
        >
          <div class="text-xs font-medium uppercase text-neutral-500">{{ t('databox.receipts.candidatesHint') }}</div>
          <div
            v-for="c in lastUpload.candidates"
            :key="c.id"
            class="flex flex-wrap items-center justify-between gap-2 rounded-md bg-surface p-2"
          >
            <div class="min-w-0">
              <div class="font-medium">{{ c.subject }}</div>
              <div class="text-xs text-neutral-500">
                {{ c.agenda_code }} · <code>{{ c.correlation_reference }}</code> · {{ c.created_at }}
              </div>
              <div v-if="c.reasons.length" class="text-xs text-neutral-500">
                {{ c.reasons.map(r => t(`databox.receipts.reasons.${r}`)).join(' · ') }}
              </div>
            </div>
            <button
              type="button"
              :class="btnOutlineSm('primary')"
              :disabled="busyId === c.id"
              @click="assignReceipt(lastUpload.inbox_message_id, c.id)"
            >
              {{ t('databox.receipts.assign') }}
            </button>
          </div>
        </div>
      </div>

      <!-- Nespárované doručenky. Nezmizely, jen čekají na člověka. -->
      <div
        v-if="unmatchedReceipts.length"
        class="rounded-lg border border-neutral-200 bg-surface p-4"
      >
        <h2 class="font-medium">{{ t('databox.receipts.title', { count: unmatchedReceipts.length }) }}</h2>
        <details class="text-sm" data-test="databox-explain">
          <summary class="cursor-pointer select-none text-xs font-medium text-neutral-500">{{ t('databox.explain_toggle') }}</summary>
          <p class="mt-1 text-sm text-neutral-500">{{ t('databox.receipts.intro') }}</p>
        </details>
        <div v-for="m in unmatchedReceipts" :key="m.id" class="border-t border-neutral-100 py-2">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="min-w-0">
              <div class="text-sm font-medium">{{ m.subject ?? t('databox.receipts.noSubject') }}</div>
              <div class="text-xs text-neutral-500">
                {{ t('databox.receipts.messageId') }}: <code>{{ m.external_message_id }}</code>
                <span v-if="m.delivered_at"> · {{ formatDateTime(m.delivered_at) }}</span>
              </div>
            </div>
            <button type="button" :class="btnOutlineSm('primary')" @click="showCandidates(m)">
              {{ t('databox.receipts.showCandidates') }}
            </button>
          </div>
          <div v-if="receiptCandidates[m.id]" class="mt-2 space-y-2">
            <p v-if="!receiptCandidates[m.id].length" class="text-sm text-neutral-500">
              {{ t('databox.receipts.noCandidates') }}
            </p>
            <div
              v-for="c in receiptCandidates[m.id]"
              :key="c.id"
              class="flex flex-wrap items-center justify-between gap-2 rounded-md bg-neutral-50 p-2"
            >
              <div class="min-w-0 text-sm">
                <div class="font-medium">{{ c.subject }}</div>
                <div class="text-xs text-neutral-500">
                  {{ c.agenda_code }} · <code>{{ c.correlation_reference }}</code>
                  <span v-if="c.reasons.length">
                    · {{ c.reasons.map(r => t(`databox.receipts.reasons.${r}`)).join(' · ') }}
                  </span>
                </div>
              </div>
              <button
                type="button"
                :class="btnOutlineSm('primary')"
                :disabled="busyId === c.id"
                @click="assignReceipt(m.id, c.id)"
              >
                {{ t('databox.receipts.assign') }}
              </button>
            </div>
          </div>
        </div>
      </div>

      <div class="flex flex-wrap gap-2">
        <button
          v-if="receiptsAwaiting.length"
          type="button"
          class="whitespace-nowrap"
          :class="btnFilled('primary')"
          data-test="outbox-receipts-batch-jump"
          @click="scrollToReceiptsBatch"
        >
          <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.download" />
          </svg>
          {{ t('databox.outbox.receiptsBatch.title') }} ({{ receiptsAwaiting.length }})
        </button>
        <button type="button" :class="btnOutline('neutral')" :disabled="saving" @click="openReceiptPicker(null)">
          <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.upload" />
          </svg>
          {{ t('databox.receipts.uploadAny') }}
        </button>
      </div>

      <!-- ── Výsledek návratu z datové schránky ──
           Nezmizí jako toast: u nejistého konce z něj plyne pokyn
           „neodesílejte znovu, dokud si to neověříte v odeslaných zprávách". -->
      <div
        v-if="gatewayNotice"
        class="rounded-lg border p-3 text-sm"
        :class="gatewayNotice.state === 'approved'
          ? 'border-success-500/50 bg-success-50 text-success-800 dark:text-success-200'
          : gatewayNotice.state === 'uncertain'
            ? 'border-warning-500/50 bg-warning-50 text-warning-800 dark:text-warning-200'
            : 'border-neutral-200 bg-neutral-50 text-neutral-700'"
      >
        <div class="font-medium">{{ t(`databox.gateway.state.${gatewayNotice.state}`) }}</div>
        <p class="mt-1">{{ gatewayNotice.message }}</p>
        <p v-if="gatewayNotice.messageId" class="mt-1">
          {{ t('databox.receipts.messageId') }}: <code>{{ gatewayNotice.messageId }}</code>
        </p>
        <p v-if="gatewayNotice.state === 'approved'" class="mt-1 text-xs">
          {{ t('databox.gateway.receiptManual') }}
        </p>
        <button type="button" :class="[btnOutlineSm('neutral'), 'mt-2']" @click="gatewayNotice = null">
          {{ t('common.close') }}
        </button>
      </div>

      <EmptyState v-if="!loading && outbox.length === 0" icon="send" :title="t('databox.outbox.empty')" />

      <div
        v-for="row in outbox"
        :key="row.id"
        class="rounded-lg border bg-surface p-4"
        :class="row.id === focusOutboxId
          ? 'border-primary-500 ring-2 ring-primary-500/20'
          : 'border-neutral-200'"
        :data-test="row.id === focusOutboxId ? 'outbox-focused' : undefined"
      >
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="min-w-0">
            <div class="font-medium">{{ row.subject }}</div>
            <div class="text-sm text-neutral-500">
              {{ row.agenda_code }} ·
              <button
                type="button"
                class="cursor-pointer underline decoration-dotted underline-offset-2 hover:text-primary-700 disabled:cursor-default disabled:no-underline disabled:opacity-60"
                :disabled="downloadingArtifact === row.id"
                :title="t('databox.outbox.downloadArtifactHint')"
                data-test="outbox-artifact-download"
                @click="downloadArtifact(row)"
              >{{ row.artifact_filename }}</button>
              <template v-if="row.companion_filename">
                +
                <button
                  type="button"
                  class="cursor-pointer underline decoration-dotted underline-offset-2 hover:text-primary-700 disabled:cursor-default disabled:no-underline disabled:opacity-60"
                  :disabled="downloadingArtifact === row.id"
                  data-test="outbox-artifact-download-companion"
                  @click="downloadArtifact(row, true)"
                >{{ row.companion_filename }}</button>
              </template>
              <span v-if="row.recipient_box_id"> · <code>{{ row.recipient_box_id }}</code></span>
            </div>
            <div class="mt-1 text-xs text-neutral-400">
              {{ t('databox.outbox.reference') }}: <code>{{ row.correlation_reference }}</code>
            </div>
          </div>

          <!-- DVĚ osy vedle sebe. Nikdy jeden sloučený štítek. -->
          <div class="flex flex-wrap items-center gap-2">
            <span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="dispatchTone(provenSent(row) ? 'delivered' : row.dispatch_state)" data-test="outbox-dispatch">
              {{ provenSent(row) ? t('databox.outbox.provenSentState') : t(`databox.dispatch.${row.dispatch_state}`) }}
            </span>
            <span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="outboxAcceptanceTone(row)" data-test="outbox-acceptance">
              {{ outboxAcceptanceLabel(row) }}
            </span>
          </div>
        </div>

        <p v-if="row.agenda_code === 'PPZ_2026' && row.dispatch_state === 'ready'"
          class="mt-3 rounded-md bg-warning-50 p-2 text-sm text-warning-800 dark:bg-warning-900/20 dark:text-warning-200">
          {{ t('databox.outbox.healthOverviewAttachmentReview') }}
        </p>

        <!-- Věta, podle které se dá jednat -->
        <p
          v-if="row.sent_at_required"
          class="mt-3 rounded-md bg-warning-50 p-2 text-sm text-warning-800 dark:bg-warning-900/20 dark:text-warning-200"
        >
          {{ t('databox.outbox.sentAtRequired') }}
        </p>
        <p
          v-else-if="settledByDelivery(row)"
          class="mt-3 rounded-md bg-neutral-50 p-2 text-sm text-neutral-600"
          data-test="outbox-settled-by-delivery"
        >
          {{ t('databox.outbox.settledByDelivery') }}
        </p>
        <p
          v-else-if="row.dispatch_state === 'delivered' && row.acceptance_state === 'unknown'"
          class="mt-3 rounded-md bg-neutral-50 p-2 text-sm text-neutral-600"
        >
          {{ t('databox.outbox.deliveredNotProcessed') }}
        </p>
        <p
          v-else-if="row.dispatch_state === 'send_uncertain' || row.dispatch_state === 'sending'"
          class="mt-3 rounded-md bg-warning-50 p-2 text-sm text-warning-800 dark:bg-warning-900/20 dark:text-warning-200"
        >
          {{ t('databox.outbox.uncertainHint') }}
        </p>
        <p
          v-else-if="row.last_error_message && !provenSent(row)"
          class="mt-3 rounded-md bg-danger-50 p-2 text-sm text-danger-700 dark:bg-danger-900/20 dark:text-danger-200"
        >
          {{ row.last_error_message }}
        </p>
        <p
          v-if="row.resend_blocked && ['failed', 'cancelled'].includes(row.dispatch_state)"
          data-test="outbox-resend-blocked"
          class="mt-3 rounded-md bg-neutral-50 p-2 text-sm text-neutral-600"
        >
          {{ provenSent(row) ? t('databox.outbox.provenSent') : t(row.artifact_kind === 'payroll_submission' ? 'databox.outbox.resendPayroll' : 'databox.outbox.resendInArchive') }}
        </p>

        <div v-if="isIncomeTaxMessage(row)" class="mt-3 flex flex-wrap items-center gap-2 text-xs text-neutral-600">
          <a v-if="canDownloadTaxXml" :href="epoSubmissionsApi.xmlUrl(row.artifact_id)" data-test="outbox-archive-xml" class="font-medium text-primary-700 underline">
            {{ t('databox.outbox.archiveXml') }}
          </a>
          <a :href="EPO_XML_UPLOAD_URL" target="_blank" rel="noopener noreferrer" class="font-medium text-primary-700 underline">
            {{ t('databox.outbox.xmlPortal') }}
          </a>
          <span>{{ t('databox.outbox.xmlPortalHint') }}</span>
        </div>

        <!-- ── Zrušená zpráva ≠ smazané podání ──
             Kořen zmatku: „Zrušit" ruší odchozí zprávu, ale hlášení dál čeká
             na odeslání a jiná obrazovka ho poctivě ukazuje jako připravené.
             Obě mají pravdu o něčem jiném; tady se to říká nahlas. -->
        <p
          v-if="row.dispatch_state === 'cancelled' && row.source_obligation?.pending && !provenSent(row)"
          class="mt-3 rounded-md bg-warning-50 p-2 text-sm text-warning-800 dark:bg-warning-900/20 dark:text-warning-200"
          data-test="outbox-source-still-pending"
        >
          {{ t('databox.outbox.cancelledStillPending', {
            agenda: row.source_obligation.agenda_code ?? row.agenda_code,
            period: row.source_obligation.period ?? '',
          }) }}
          <RouterLink
            v-if="sourceObligationLink(row)"
            :to="sourceObligationLink(row) as string"
            class="font-medium underline underline-offset-2"
            data-test="outbox-source-link"
          >{{ t('databox.outbox.cancelledStillPendingLink') }}</RouterLink>
        </p>

        <!-- Proč se zrušená zpráva nesmí smazat. Věta u řádku, ne chyba
             po kliknutí na tlačítko, které se nemělo nabídnout. -->
        <p
          v-if="deleteBlockedReason(row)"
          class="mt-3 text-sm text-neutral-500"
          data-test="outbox-delete-blocked"
        >
          {{ deleteBlockedReason(row) }}
        </p>

        <!-- ── Co udělat teď ──
             Ne nápověda někde stranou: konkrétní postup u konkrétního podání,
             včetně čísla jednacího, díky kterému se doručenka spáruje sama. -->
        <div
          v-if="needsManualSteps(row)"
          class="mt-3 rounded-md border border-primary-500/40 bg-primary-50 p-3 text-sm"
        >
          <div class="font-medium">{{ t('databox.manual.title') }}</div>
          <ol class="mt-2 list-decimal space-y-1 pl-5">
            <li>
              {{ t('databox.manual.step1') }}
              <button
                type="button"
                class="cursor-pointer font-medium text-primary-700 underline underline-offset-2 hover:text-primary-800 disabled:cursor-default disabled:no-underline disabled:opacity-60"
                :disabled="downloadingArtifact === row.id"
                data-test="outbox-artifact-download-step"
                @click="downloadArtifact(row)"
              >{{ row.artifact_filename }}</button>
              <template v-if="row.companion_filename">
                +
                <button
                  type="button"
                  class="cursor-pointer font-medium text-primary-700 underline underline-offset-2 hover:text-primary-800 disabled:cursor-default disabled:no-underline disabled:opacity-60"
                  :disabled="downloadingArtifact === row.id"
                  data-test="outbox-artifact-download-step-companion"
                  @click="downloadArtifact(row, true)"
                >{{ row.companion_filename }}</button>
              </template>
            </li>
            <li>
              {{ t('databox.manual.step2', { box: row.recipient_box_id ?? '—' }) }}
              <code class="rounded bg-surface px-1">{{ row.correlation_reference }}</code>
            </li>
            <li>{{ t('databox.manual.step3') }}</li>
            <li>{{ t('databox.manual.step4') }}</li>
          </ol>
          <p class="mt-2 text-xs text-neutral-600">{{ t('databox.manual.why') }}</p>
        </div>

        <!-- Doručenka jako důkaz — a hned vedle poctivé „podpis neověřujeme". -->
        <p
          v-if="row.receipt_document_id"
          class="mt-3 rounded-md bg-neutral-50 p-2 text-sm text-neutral-600"
        >
          {{ t('databox.outbox.receiptAttached', { at: formatDateTime(row.receipt_attached_at) }) }}
          <span v-if="row.receipt_matched_by">
            ({{ t(`databox.receipts.matchedBy.${row.receipt_matched_by}`) }})
          </span>
          - {{ t('databox.outbox.receiptUnverified') }}
        </p>
        <p v-else-if="row.dispatch_mode === 'manual'" class="mt-3 text-sm text-neutral-500">
          {{ t('databox.outbox.manualDispatch') }}
        </p>

        <p
          v-if="row.artifact_validation_status === 'failed'"
          class="mt-3 rounded-md bg-danger-50 p-2 text-sm text-danger-700 dark:bg-danger-900/20 dark:text-danger-200"
        >
          {{ provenSent(row) ? t('databox.outbox.provenValidationFailed') : t('databox.outbox.validationFailed') }}
        </p>

        <div
          v-if="sendOpenFor === row.id && primaryAction(row) === 'send'"
          class="mt-3 rounded-md border border-primary-200 bg-primary-50/40 p-3"
          data-test="outbox-send-methods"
        >
          <IsdsSendMethods
            :outbox-id="row.id"
            :environment="environment"
            @sent="onOutboxSent"
          />
        </div>

        <!-- „Odeslal jsem to" — ID zprávy je přesný identifikátor, ne formalita. -->
        <div
          v-if="markSentFor === row.id && canMarkSent(row)"
          class="mt-3 rounded-md border border-neutral-200 p-3"
        >
          <label class="block">
            <span class="text-sm font-medium">{{ t('databox.outbox.messageIdLabel') }}</span>
            <input v-model="markSentMessageId" data-test="outbox-message-id" :readonly="!!row.sent_at_required && !!row.external_message_id" type="text" maxlength="64" class="form-input mt-1 w-full sm:w-72" />
            <span class="mt-1 block text-xs text-neutral-500">
              {{ t('databox.outbox.messageIdHint') }}
            </span>
          </label>
          <label v-if="isIncomeTaxMessage(row)" class="mt-3 block">
            <span class="text-sm font-medium">{{ t('databox.outbox.sentAtLabel') }}</span>
            <input v-model="markSentAt" type="datetime-local" step="1" required data-test="outbox-sent-at" class="form-input mt-1 block w-full sm:w-72" />
            <span class="mt-1 block text-xs text-neutral-500">
              {{ t('databox.outbox.sentAtHint', { zone: localTimeZone }) }}
            </span>
          </label>
          <div class="mt-3 flex flex-wrap gap-2">
            <button
              type="button"
              data-test="outbox-mark-sent-confirm"
              :class="btnFilled('primary')"
              :disabled="busyId === row.id"
              @click="submitMarkSent(row)"
            >
              <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" />
              </svg>
              {{ t(row.sent_at_required ? 'databox.outbox.saveSentAt' : 'databox.outbox.markSentConfirm') }}
            </button>
            <button type="button" :class="btnOutline('neutral')" @click="markSentFor = null">
              {{ t('common.cancel') }}
            </button>
          </div>
        </div>

        <div class="mt-3 flex flex-wrap gap-2">
          <button
            v-if="primaryAction(row) === 'send'"
            type="button"
            class="whitespace-nowrap"
            :class="btnFilled('primary')"
            :disabled="busyId === row.id"
            :aria-expanded="sendOpenFor === row.id"
            data-test="outbox-send"
            @click="toggleSend(row)"
          >
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" :d="sendOpenFor === row.id ? ICONS.x : ICONS.send" />
            </svg>
            {{ sendOpenFor === row.id ? t('databox.outbox.sendHide') : t('databox.outbox.send') }}
          </button>
          <button
            v-if="canMarkSent(row) && markSentFor !== row.id"
            type="button"
            class="whitespace-nowrap"
            :class="btnOutline('neutral')"
            :disabled="busyId === row.id"
            data-test="outbox-mark-sent"
            @click="startMarkSent(row)"
          >
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" />
            </svg>
            {{ t(row.sent_at_required ? 'databox.outbox.addSentAt' : 'databox.outbox.markSent') }}
          </button>
          <button
            v-if="primaryAction(row) === 'uploadReceipt'"
            type="button"
            :class="btnFilled('success')"
            :disabled="saving"
            @click="openReceiptPicker(row.id)"
          >
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.upload" />
            </svg>
            {{ t('databox.outbox.uploadReceipt') }}
          </button>
          <button
            v-else-if="row.channel === 'isds' && !row.receipt_document_id && (row.dispatch_state !== 'cancelled' || isIncomeTaxMessage(row))"
            type="button"
            :class="btnOutline('neutral')"
            :disabled="saving"
            @click="openReceiptPicker(row.id)"
          >
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.upload" />
            </svg>
            {{ t('databox.outbox.uploadReceipt') }}
          </button>
          <button
            v-if="receiptsAwaiting.some(item => item.id === row.id) && receiptsAccess.state.choices.some(
              choice => !row.isds_sender_box_id || choice.box_id === row.isds_sender_box_id
            )"
            type="button"
            :class="btnOutline('neutral')"
            :disabled="busyId === row.id"
            data-test="outbox-saved-receipt"
            @click="toggleReceiptRow(row.id)"
          >
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.download" stroke-linecap="round" stroke-linejoin="round" /></svg>
            {{ t('databox.savedAccess.downloadReceipt') }}
          </button>
          <button
            v-if="primaryAction(row) === 'confirm'"
            type="button"
            :class="btnFilled('success')"
            :disabled="busyId === row.id"
            @click="confirmSend(row)"
          >
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.send" />
            </svg>
            {{ t('databox.outbox.confirmSend') }}
          </button>
          <button
            v-if="primaryAction(row) === 'resolve'"
            type="button"
            :class="btnFilled('warning')"
            :disabled="busyId === row.id"
            @click="toggleResolve(row)"
          >
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.search" />
            </svg>
            {{ t('databox.outbox.resolve') }}
          </button>
          <button
            v-if="row.payroll_can_verify_not_sent"
            type="button"
            :class="btnOutline('warning')"
            :disabled="busyId === row.id"
            data-test="outbox-verify-payroll-not-sent"
            @click="verifyPayrollNotSent(row)"
          >
            {{ t('databox.outbox.verifyPayrollNotSent') }}
          </button>
          <button type="button" :class="btnOutline('neutral')" @click="toggleAttempts(row)">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.doc" />
            </svg>
            {{ t('databox.outbox.attempts') }}
          </button>
          <button
            v-if="row.dispatch_state === 'ready'"
            type="button"
            :class="btnOutline('danger')"
            :disabled="busyId === row.id"
            @click="cancelSubmission(row)"
          >
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" />
            </svg>
            {{ t('databox.outbox.cancel') }}
          </button>
          <!-- Zrušená zpráva, která nikdy neopustila aplikaci, nedokládá nic.
               Tlačítko se nabídne jen když to server dovolí; doklad o skutečně
               podaném podání smazat nelze. -->
          <button
            v-if="canDeleteSubmission(row)"
            type="button"
            :class="btnOutline('danger')"
            :disabled="busyId === row.id"
            data-test="outbox-delete"
            @click="deleteSubmission(row)"
          >
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" />
            </svg>
            {{ t('databox.outbox.delete') }}
          </button>
        </div>

        <div v-if="resolveRowId === row.id" class="mt-3 rounded-md border border-neutral-200 p-3">
          <IsdsSavedAccessPicker :access="resolveAccess" :box-id="row.isds_sender_box_id" :disabled="busyId === row.id" />
          <p v-if="!resolveAccess.state.choices.some(choice => choice.box_id === row.isds_sender_box_id)" class="mt-2 text-sm text-neutral-600">
            {{ t('databox.savedAccess.resolveBox', { box: row.isds_sender_box_id }) }}
          </p>
          <button type="button" :class="[btnFilled('warning'), 'mt-3']" :disabled="busyId === row.id || !canUseResolveAccess" data-test="outbox-resolve-saved-submit" @click="resolveWithSavedAccess(row)">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.search" stroke-linecap="round" stroke-linejoin="round" /></svg>
            {{ t('databox.outbox.resolve') }}
          </button>
        </div>
        <div v-if="receiptRowId === row.id" class="mt-3 rounded-md border border-neutral-200 p-3">
          <IsdsSavedAccessPicker :access="receiptRowAccess" :box-id="row.isds_sender_box_id" :disabled="busyId === row.id" />
          <button type="button" :class="[btnFilled('primary'), 'mt-3']" :disabled="busyId === row.id || !canUseReceiptRowAccess" data-test="outbox-receipt-saved-submit" @click="fetchReceiptWithSavedAccess(row)">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.download" stroke-linecap="round" stroke-linejoin="round" /></svg>
            {{ t('databox.savedAccess.downloadReceipt') }}
          </button>
        </div>

        <div v-if="expanded === row.id" class="mt-3 overflow-x-auto">
          <table class="w-full text-sm">
            <thead>
              <tr class="text-left text-xs uppercase text-neutral-400">
                <th class="py-1 pr-3">#</th>
                <th class="py-1 pr-3">{{ t('databox.outbox.attemptOutcome') }}</th>
                <th class="py-1 pr-3">{{ t('databox.outbox.messageId') }}</th>
                <th class="py-1 pr-3">{{ t('databox.outbox.startedAt') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="a in attempts[row.id] ?? []" :key="a.id" class="border-t border-neutral-100">
                <td class="py-1 pr-3">{{ a.attempt_no }}</td>
                <td class="py-1 pr-3">{{ t(`databox.attempt.${a.outcome}`) }}</td>
                <td class="py-1 pr-3"><code>{{ a.external_message_id ?? '—' }}</code></td>
                <td class="py-1 pr-3">{{ a.started_at }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!--
        Hromadné stažení dodejek. Jedno přihlášení vyřídí všechny čekající
        zprávy: potvrzovat Mobilní klíč u každé zvlášť znamená, že to účetní
        po uzávěrce přestane dělat. Ruční nahrání u řádku zůstává jako záloha.
      -->
      <div
        v-if="receiptsAwaiting.length"
        class="min-w-0 rounded-lg border border-neutral-200 bg-surface p-4 shadow-sm"
        data-test="outbox-receipts-batch"
      >
        <h2 class="font-medium text-neutral-900">{{ t('databox.outbox.receiptsBatch.title') }}</h2>
        <details class="text-sm" data-test="databox-explain">
          <summary class="cursor-pointer select-none text-xs font-medium text-neutral-500">{{ t('databox.explain_toggle') }}</summary>
          <p class="mt-1 text-sm text-neutral-500">{{ t('databox.outbox.receiptsBatch.intro') }}</p>
        </details>
        <p class="mt-2 text-sm font-medium text-neutral-700" data-test="outbox-receipts-batch-count">
          {{ t('databox.outbox.receiptsBatch.waiting', { count: receiptsAwaiting.length }) }}
        </p>

        <div class="mt-4 grid min-w-0 gap-3 md:grid-cols-2 xl:grid-cols-4">
          <label
            v-for="method in receiptsAuthMethods"
            :key="method"
            class="flex min-w-0 cursor-pointer gap-3 rounded-lg border p-3"
            :class="receiptsAuthMethod === method ? 'border-primary-500 bg-primary-50' : 'border-neutral-200 bg-surface'"
          >
            <input v-model="receiptsAuthMethod" type="radio" :value="method" class="mt-0.5" :disabled="receiptsBusy" />
            <span class="min-w-0 break-words">
              <span class="block text-sm font-medium text-neutral-900">{{ inboxMethodText(method, 'title') }}</span>
              <span class="mt-1 block text-xs text-neutral-500">{{ inboxMethodText(method, 'description') }}</span>
              <span v-if="method === 'certificate' && !currentCredential" class="mt-1 block text-xs text-warning-700 dark:text-warning-300">
                {{ t('databox.inbox.certificateMissing') }}
              </span>
            </span>
          </label>
        </div>

        <p
          v-if="environment === 'test'"
          class="mt-3 rounded-md border border-warning-200 bg-warning-50 p-2 text-xs text-warning-800"
        >
          {{ t('databox.outbox.mobileKey.testEnvironmentWarning') }}
        </p>

        <IsdsSavedAccessPicker
          v-if="receiptsAuthMethod === 'saved'"
          class="mt-4"
          :access="receiptsAccess"
          :disabled="receiptsBusy"
        />
        <div
          v-else-if="receiptsAuthMethod !== 'certificate' && !(receiptsAuthMethod === 'sms' && receiptsSmsFlowToken)"
          class="mt-4 grid gap-3 sm:grid-cols-2"
        >
          <label class="block">
            <span class="text-sm font-medium">{{ t('databox.inbox.username') }}</span>
            <input
              v-model="receiptsUsername"
              type="text"
              maxlength="128"
              autocomplete="username"
              class="form-input mt-1 w-full"
              data-test="outbox-receipts-batch-username"
            />
          </label>
          <label v-if="receiptsAuthMethod === 'password' || receiptsAuthMethod === 'sms'" class="block">
            <span class="text-sm font-medium">{{ t('databox.inbox.password') }}</span>
            <input v-model="receiptsPassword" type="password" maxlength="512" autocomplete="current-password" class="form-input mt-1 w-full" />
          </label>
          <label v-else-if="receiptsAuthMethod === 'mobile_key'" class="block">
            <span class="text-sm font-medium">{{ t('databox.inbox.communicationCode') }}</span>
            <input
              v-model="receiptsCommunicationCode"
              type="password"
              maxlength="512"
              autocomplete="off"
              class="form-input mt-1 w-full"
              :placeholder="savedMobileCredential?.saved ? t('databox.inbox.savedCommunicationCodePlaceholder') : ''"
            />
            <span class="mt-1 block text-xs text-neutral-500">{{ t('databox.inbox.communicationCodeHint') }}</span>
          </label>
        </div>

        <label v-if="receiptsAuthMethod === 'password'" class="mt-3 flex items-center gap-2 text-sm">
          <input v-model="receiptsAccess.state.remember" type="checkbox" :disabled="receiptsBusy" data-test="isds-remember-access">
          <span>{{ t('databox.savedAccess.remember') }}</span>
        </label>

        <!-- Uložený přístup je jeden trezor na firmu, uživatele a prostředí.
             Dávka ho jen používá; zapomenout ho jde tam, kde se ukládá. -->
        <p
          v-if="receiptsAuthMethod === 'mobile_key' && savedMobileCredential?.saved"
          class="mt-3 text-sm text-success-700 dark:text-success-300"
          data-test="outbox-receipts-batch-saved-credential"
        >
          {{ t('databox.inbox.mobileCredentialSaved', { username: savedMobileCredential.username }) }}
        </p>

        <div v-if="receiptsAuthMethod === 'sms' && receiptsSmsFlowToken" class="mt-4 grid gap-3 sm:grid-cols-2">
          <label class="block">
            <span class="text-sm font-medium">{{ t('databox.inbox.smsCode') }}</span>
            <input v-model="receiptsSmsCode" type="text" inputmode="numeric" autocomplete="one-time-code" class="form-input mt-1 w-full" />
          </label>
          <div class="flex flex-wrap items-end gap-2">
            <button
              type="button"
              :class="btnOutlineSm('neutral')"
              :disabled="receiptsBusy"
              @click="resetReceiptsAuth()"
            >
              {{ t('databox.inbox.requestNewSms') }}
            </button>
          </div>
        </div>

        <p
          v-if="receiptsStatus"
          class="mt-4 rounded-lg border border-primary-500/40 bg-primary-50 p-3 text-sm text-primary-800 dark:text-primary-200"
          data-test="outbox-receipts-batch-status"
        >
          {{ receiptsStatus }}
        </p>

        <div class="mt-4 flex flex-wrap justify-end gap-2">
          <button
            type="button"
            :class="btnFilled('primary')"
            :disabled="receiptsBusy || receiptsFlowToken !== '' || (receiptsAuthMethod === 'certificate' && !currentCredential) || (receiptsAuthMethod === 'saved' && !canUseReceiptsSavedAccess)"
            data-test="outbox-receipts-batch-submit"
            @click="downloadReceiptsBatch"
          >
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.download" />
            </svg>
            {{ receiptsAuthMethod === 'mobile_key'
              ? t('databox.inbox.startMobileKey')
              : receiptsAuthMethod === 'sms'
                ? (receiptsSmsFlowToken ? t('databox.outbox.receiptsBatch.confirmSms') : t('databox.inbox.sendSms'))
                : t('databox.outbox.receiptsBatch.action') }}
          </button>
        </div>
      </div>

      <!--
        Výsledek po zprávách. Prázdno by tady bylo nejhorší odpověď: účetní
        potvrdila přihlášení v mobilu a musí vidět, co z toho vzešlo.
      -->
      <div
        v-if="receiptsResult"
        class="min-w-0 rounded-lg border border-neutral-200 bg-surface p-4 text-sm shadow-sm"
        data-test="outbox-receipts-batch-result"
      >
        <div class="font-medium text-neutral-900">
          {{ t('databox.outbox.receiptsBatch.summary', {
            attached: receiptsResult.attached,
            pending: receiptsResult.pending,
            failed: receiptsResult.failed,
          }) }}
        </div>
        <ul class="mt-3 space-y-2">
          <li
            v-for="item in receiptsResult.items"
            :key="item.outbox_id"
            class="rounded-md border border-neutral-200 bg-surface p-2"
          >
            <div class="font-medium text-neutral-800">{{ item.subject ?? '—' }}</div>
            <div
              class="mt-0.5 text-xs"
              :class="item.status === 'failed'
                ? 'text-danger-700 dark:text-danger-300'
                : item.status === 'not_available'
                  ? 'text-neutral-500'
                  : 'text-success-700 dark:text-success-300'"
            >
              {{ item.message }}
            </div>
          </li>
        </ul>
      </div>

      <PaginationBar
        v-if="outboxTotal > outboxPageSize"
        data-test="outbox-pagination"
        :page="outboxPage"
        :per-page="outboxPageSize"
        :total="outboxTotal"
        @update:page="goToOutboxPage"
      />
    </section>

    <!-- ─────────────── Příchozí ─────────────── -->
    <section v-else-if="tab === 'inbox'" class="space-y-4">
      <!-- Prázdno vs. porucha musí být rozlišitelné na první pohled -->
      <div
        v-if="pollState && pollState.consecutive_failures > 0"
        class="rounded-lg border border-danger-500/50 bg-danger-50 p-3 text-sm text-danger-800 dark:text-danger-200"
      >
        {{ t('databox.inbox.unreachable', { count: pollState.consecutive_failures }) }}
        <div v-if="pollState.last_ok_at" class="mt-1 text-xs">
          {{ t('databox.inbox.lastOkAt', { at: formatUtcDateTime(pollState.last_ok_at) }) }}
        </div>
      </div>
      <div v-else-if="pollState?.last_ok_at" class="text-sm text-neutral-500">
        {{ t('databox.inbox.lastOkAt', { at: formatUtcDateTime(pollState.last_ok_at) }) }}
      </div>

      <details :open="Boolean(smsFlowToken || mobileFlowToken)" class="min-w-0 rounded-lg border border-neutral-200 bg-surface px-4 py-3 shadow-sm" data-test="inbox-fetch-details">
        <summary class="cursor-pointer font-medium text-neutral-900">{{ t('databox.inbox.openFetch') }}</summary>
        <p class="mt-1 text-sm text-neutral-500">{{ t('databox.inbox.authIntro') }}</p>

        <div class="mt-4 grid min-w-0 gap-3 md:grid-cols-2 xl:grid-cols-4">
          <label
            v-for="method in inboxAuthMethods"
            :key="method"
            class="flex min-w-0 cursor-pointer gap-3 rounded-lg border p-3"
            :class="inboxAuthMethod === method ? 'border-primary-500 bg-primary-50' : 'border-neutral-200 bg-surface'"
          >
            <input v-model="inboxAuthMethod" type="radio" :value="method" class="mt-0.5" :disabled="saving" />
            <span class="min-w-0 break-words">
              <span class="block text-sm font-medium text-neutral-900">{{ inboxMethodText(method, 'title') }}</span>
              <span class="mt-1 block text-xs text-neutral-500">{{ inboxMethodText(method, 'description') }}</span>
              <span v-if="method === 'certificate' && !currentCredential" class="mt-1 block text-xs text-warning-700 dark:text-warning-300">
                {{ t('databox.inbox.certificateMissing') }}
              </span>
            </span>
          </label>
        </div>

        <IsdsSavedAccessPicker
          v-if="inboxAuthMethod === 'saved'"
          class="mt-4"
          :access="inboxAccess"
          :disabled="saving"
        />
        <div
          v-else-if="inboxAuthMethod !== 'certificate' && !(inboxAuthMethod === 'sms' && smsFlowToken)"
          class="mt-4 grid gap-3 sm:grid-cols-2"
        >
          <label class="block">
            <span class="text-sm font-medium">{{ t('databox.inbox.username') }}</span>
            <input v-model="inboxUsername" type="text" autocomplete="username" class="form-input mt-1 w-full" />
          </label>
          <label v-if="inboxAuthMethod === 'password' || inboxAuthMethod === 'sms'" class="block">
            <span class="text-sm font-medium">{{ t('databox.inbox.password') }}</span>
            <input v-model="inboxPassword" type="password" autocomplete="current-password" class="form-input mt-1 w-full" />
          </label>
          <label v-else-if="inboxAuthMethod === 'mobile_key'" class="block">
            <span class="text-sm font-medium">{{ t('databox.inbox.communicationCode') }}</span>
            <input
              v-model="mobileCommunicationCode"
              type="password"
              autocomplete="off"
              class="form-input mt-1 w-full"
              :placeholder="savedMobileCredential?.saved ? t('databox.inbox.savedCommunicationCodePlaceholder') : ''"
            />
            <span class="mt-1 block text-xs text-neutral-500">{{ t('databox.inbox.communicationCodeHint') }}</span>
          </label>
        </div>

        <label v-if="inboxAuthMethod === 'password'" class="mt-3 flex items-center gap-2 text-sm">
          <input v-model="inboxAccess.state.remember" type="checkbox" :disabled="saving" data-test="isds-remember-access">
          <span>{{ t('databox.savedAccess.remember') }}</span>
        </label>

        <div v-if="inboxAuthMethod === 'mobile_key'" class="mt-3 flex flex-wrap items-center gap-3 text-sm">
          <label v-if="!savedMobileCredential?.saved || mobileCommunicationCode" class="flex items-center gap-2">
            <input v-model="rememberMobileCredential" type="checkbox" />
            <span>{{ t('databox.inbox.rememberMobileCredential') }}</span>
          </label>
          <template v-if="savedMobileCredential?.saved">
            <span class="text-success-700 dark:text-success-300">
              {{ t('databox.inbox.mobileCredentialSaved', { username: savedMobileCredential.username }) }}
            </span>
            <button type="button" :class="btnOutlineSm('danger')" :disabled="saving" @click="forgetMobileCredential">
              {{ t('databox.inbox.forgetMobileCredential') }}
            </button>
          </template>
        </div>

        <div v-if="inboxAuthMethod === 'sms' && smsFlowToken" class="mt-4 grid gap-3 sm:grid-cols-2">
          <label class="block">
            <span class="text-sm font-medium">{{ t('databox.inbox.smsCode') }}</span>
            <input v-model="smsCode" type="text" inputmode="numeric" autocomplete="one-time-code" class="form-input mt-1 w-full" />
          </label>
          <div class="flex flex-wrap items-end gap-2">
            <button
              type="button"
              :class="btnOutlineSm('neutral')"
              :disabled="saving"
              @click="smsFlowToken = ''; smsCode = ''; smsStatus = ''"
            >
              {{ t('databox.inbox.requestNewSms') }}
            </button>
          </div>
        </div>

        <div v-if="smsStatus" class="mt-4 rounded-lg border border-primary-500/40 bg-primary-50 p-3 text-sm text-primary-800 dark:text-primary-200">
          {{ smsStatus }}
        </div>

        <div v-if="mobileStatus" class="mt-4 rounded-lg border border-primary-500/40 bg-primary-50 p-3 text-sm text-primary-800 dark:text-primary-200">
          {{ mobileStatus }}
        </div>

        <label class="mt-4 flex gap-3 rounded-lg border border-warning-500/50 bg-warning-50 p-3 text-sm text-warning-900 dark:text-warning-100">
          <input v-model="inboxAcknowledged" type="checkbox" class="mt-0.5" :disabled="saving" data-test="inbox-poll-acknowledge" />
          <span>{{ t('databox.polling.acknowledge') }}</span>
        </label>

        <div class="mt-4 flex flex-wrap justify-end gap-2">
          <button
            type="button"
            :class="btnFilled('primary')"
            :disabled="saving || mobileFlowToken !== '' || (inboxAuthMethod === 'certificate' && !currentCredential) || (inboxAuthMethod === 'saved' && !canUseInboxSavedAccess)"
            data-test="inbox-poll-submit"
            @click="pollInbox"
          >
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.inbox" />
            </svg>
            {{ inboxAuthMethod === 'mobile_key'
              ? t('databox.inbox.startMobileKey')
              : inboxAuthMethod === 'sms'
                ? (smsFlowToken ? t('databox.inbox.confirmSmsAndFetch') : t('databox.inbox.sendSms'))
                : t('databox.inbox.fetchOnce') }}
          </button>
        </div>
      </details>

      <!--
        Přehled zpráv: kategorie vlevo (na mobilu řada odznaků nad seznamem),
        filtry, hledání a řazení nad seznamem. Stav filtrů je v URL.
      -->
      <div class="grid gap-4 lg:grid-cols-[15rem_minmax(0,1fr)]" data-test="inbox-browser">
        <aside v-if="inboxSupportsCategories" class="min-w-0">
          <InboxCategoryNav
            :categories="inboxCategories"
            :counts="inboxFacets?.categories ?? []"
            :selected="inboxFilters.category"
            :can-manage="true"
            @select="applyInboxFilters({ category: $event })"
            @manage="categoryManagerOpen = true"
          />
        </aside>

        <div class="min-w-0 space-y-3" :class="inboxSupportsCategories ? '' : 'lg:col-span-2'">
          <PeriodFilterBar
            :year="inboxYear"
            :month="inboxMonth"
            :years="inboxYears"
            :total="inboxTotal"
            @update:year="applyInboxPeriod({ year: $event })"
            @update:month="applyInboxPeriod({ month: $event })"
          />

          <FilterBar
            :active-count="inboxActiveFilterCount"
            :chips="inboxFilterChips"
            @clear="clearInboxFilter"
            @clear-all="clearAllInboxFilters"
          >
            <template #primary>
              <form class="relative min-w-56 flex-1" role="search" @submit.prevent="submitInboxSearch">
                <svg
                  class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400"
                  fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"
                >
                  <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.search" />
                </svg>
                <input
                  v-model="inboxSearchDraft"
                  type="search"
                  maxlength="200"
                  :placeholder="t('databox.inboxBrowse.searchPlaceholder')"
                  :aria-label="t('databox.inboxBrowse.search')"
                  class="h-9 w-full rounded-md border border-neutral-300 bg-surface pl-9 pr-3 text-sm"
                  data-test="inbox-search"
                  @search="submitInboxSearch"
                  @blur="submitInboxSearch"
                />
              </form>
            </template>

            <template v-if="inboxSupportsCategories">
              <select
                :value="inboxFilters.sender ?? ''"
                class="h-9 max-w-[16rem] rounded-md border border-neutral-300 bg-surface px-3 text-sm"
                :aria-label="t('databox.inboxBrowse.filters.sender')"
                data-test="inbox-filter-sender"
                @change="onInboxSelect('sender', $event)"
              >
                <option value="">{{ t('databox.inboxBrowse.filters.anySender') }}</option>
                <option v-for="sender in inboxSenders" :key="sender.box_id" :value="sender.box_id">
                  {{ sender.name ?? sender.box_id }} ({{ sender.count }})
                </option>
              </select>
              <select
                :value="inboxFilters.type ?? ''"
                class="h-9 rounded-md border border-neutral-300 bg-surface px-3 text-sm"
                :aria-label="t('databox.inboxBrowse.filters.type')"
                data-test="inbox-filter-type"
                @change="onInboxSelect('type', $event)"
              >
                <option value="">{{ t('databox.inboxBrowse.filters.anyType') }}</option>
                <option v-for="type in inboxClassificationOptions" :key="type" :value="type">
                  {{ t(`databox.classification.${type}`) }} ({{ inboxFacets?.classifications[type] ?? 0 }})
                </option>
              </select>
              <select
                :value="inboxFilters.direction ?? ''"
                class="h-9 rounded-md border border-neutral-300 bg-surface px-3 text-sm"
                :aria-label="t('databox.inboxBrowse.filters.direction')"
                data-test="inbox-filter-direction"
                @change="onInboxSelect('direction', $event)"
              >
                <option value="">{{ t('databox.inboxBrowse.filters.anyDirection') }}</option>
                <option value="received">{{ t('databox.inboxBrowse.filters.received') }} ({{ inboxFacets?.directions.received ?? 0 }})</option>
                <option value="sent">{{ t('databox.inboxBrowse.filters.sent') }} ({{ inboxFacets?.directions.sent ?? 0 }})</option>
              </select>
              <select
                :value="inboxFilters.read ?? ''"
                class="h-9 rounded-md border border-neutral-300 bg-surface px-3 text-sm"
                :aria-label="t('databox.inboxBrowse.filters.read')"
                data-test="inbox-filter-read"
                @change="onInboxSelect('read', $event)"
              >
                <option value="">{{ t('databox.inboxBrowse.filters.anyRead') }}</option>
                <option value="unread">{{ t('databox.inboxBrowse.filters.unread') }} ({{ inboxFacets?.unread ?? 0 }})</option>
                <option value="read">{{ t('databox.inboxBrowse.filters.readOnly') }}</option>
              </select>
              <label class="inline-flex h-9 items-center gap-2 whitespace-nowrap text-sm">
                <input
                  type="checkbox"
                  :checked="inboxFilters.attachments"
                  data-test="inbox-filter-attachments"
                  @change="applyInboxFilters({ attachments: ($event.target as HTMLInputElement).checked })"
                />
                {{ t('databox.inboxBrowse.filters.attachments') }}
              </label>
              <label class="inline-flex items-center gap-2 whitespace-nowrap text-sm md:hidden">
                <span class="text-neutral-500">{{ t('databox.inboxBrowse.filters.sort') }}</span>
                <select
                  :value="inboxFilters.sort"
                  class="h-9 rounded-md border border-neutral-300 bg-surface px-3 text-sm"
                  data-test="inbox-sort"
                  @change="onInboxSortSelect"
                >
                  <option v-for="key in (['delivered', 'sender', 'subject', 'category'] as InboxSort[])" :key="key" :value="key">
                    {{ t(`databox.inboxBrowse.sort.${key}`) }}
                  </option>
                </select>
                <button
                  type="button"
                  :class="btnOutlineSm('neutral')"
                  :title="t(`databox.inboxBrowse.order.${inboxFilters.order}`)"
                  @click="toggleInboxSortColumn(inboxFilters.sort)"
                >
                  {{ inboxFilters.order === 'asc' ? '▲' : '▼' }}
                </button>
              </label>
            </template>

            <template #actions>
              <div class="flex flex-wrap gap-2" data-test="inbox-visibility">
                <button
                  type="button"
                  :class="[inboxVisibility === 'active' ? btnFilled('primary') : btnOutline('neutral'), 'whitespace-nowrap']"
                  :disabled="loading"
                  data-test="inbox-visibility-active"
                  @click="setInboxVisibility('active')"
                >
                  <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eye" />
                  </svg>
                  {{ t('databox.inbox.privacy.active') }}
                </button>
                <button
                  type="button"
                  :class="[inboxVisibility === 'hidden' ? btnFilled('primary') : btnOutline('neutral'), 'whitespace-nowrap']"
                  :disabled="loading"
                  data-test="inbox-visibility-hidden"
                  @click="setInboxVisibility('hidden')"
                >
                  <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.archive" />
                  </svg>
                  {{ t('databox.inbox.privacy.hiddenList') }}
                </button>
                <button
                  type="button"
                  :class="[btnOutline('success'), 'whitespace-nowrap']"
                  :disabled="loading || inboxMarkingAllRead || !(inboxFacets?.unread ?? 0)"
                  data-test="inbox-mark-all-read"
                  @click="markAllInboxRead"
                >
                  <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" />
                  </svg>
                  {{ t('databox.inboxBrowse.markAllRead') }}
                </button>
              </div>
            </template>
          </FilterBar>

          <EmptyState
            v-if="!loading && !inboxLoading && inbox.length === 0"
            icon="inbox"
            :title="inboxFilterChips.length > 0 || inboxFilters.category !== null
              ? t('databox.inboxBrowse.noResults')
              : t('databox.inbox.empty')"
          />

          <div v-if="inbox.length" class="space-y-3 md:hidden" data-test="inbox-mobile-list">
            <article
              v-for="m in inbox"
              :key="m.id"
              class="rounded-lg border bg-surface p-4"
              :class="isInboxUnread(m) ? 'border-primary-300' : 'border-neutral-200'"
              data-test="inbox-mobile-card"
            >
              <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                  <h3 class="break-words" :class="isInboxUnread(m) ? 'font-semibold' : 'font-medium'">
                    <span
                      v-if="isInboxUnread(m)"
                      class="mr-1 inline-block h-2 w-2 rounded-full bg-primary-600 align-middle"
                      :title="t('databox.inboxBrowse.unread')"
                    />
                    {{ m.subject ?? '—' }}
                  </h3>
                  <p class="mt-1 break-words text-sm text-neutral-500">
                    {{ m.sender_name ?? m.sender_box_id ?? '—' }}
                  </p>
                </div>
                <span
                  class="shrink-0 rounded-full px-2 py-0.5 text-xs"
                  :class="m.classification === 'unclassified'
                    ? 'bg-neutral-100 text-neutral-600'
                    : 'bg-primary-50 text-primary-700 dark:bg-primary-900/30 dark:text-primary-200'"
                >
                  {{ t(`databox.classification.${m.classification}`) }}
                </span>
              </div>

              <div v-if="inboxMessageCategory(m)" class="mt-2 flex flex-wrap items-center gap-2 text-xs">
                <span
                  class="rounded-full px-2 py-0.5"
                  :class="inboxCategoryTone(inboxMessageCategory(m)?.code)"
                  :title="m.category_source ? t(`databox.inboxBrowse.categorySource.${m.category_source}`) : undefined"
                  data-test="inbox-category-badge"
                >{{ inboxCategoryLabel(inboxMessageCategory(m), t) }}</span>
                <span v-if="m.attachment_count" class="text-neutral-500">{{ t('databox.inboxBrowse.attachments', { count: m.attachment_count }) }}</span>
                <span v-if="m.sender_ref_number" class="break-all text-neutral-500">{{ t('databox.inboxBrowse.refNumber', { ref: m.sender_ref_number }) }}</span>
                <span v-if="m.sender_ident" class="break-all text-neutral-500">{{ t('databox.inboxBrowse.fileMark', { mark: m.sender_ident }) }}</span>
              </div>

              <div v-if="!auth.payrollModuleDisabled && m.matched_payroll_submission_id" class="mt-2 text-xs text-success-700" data-test="inbox-matched-jmhz">
                <RouterLink v-if="matchedJmhzLink(m)" :to="matchedJmhzLink(m)!" class="text-primary-700 hover:underline">
                  {{ t('databox.inbox.matchedJmhz') }}
                </RouterLink>
                <span v-else>{{ t('databox.inbox.matchedJmhz') }}</span>
              </div>
              <div v-else-if="m.matched_outbox_id !== null" class="mt-2 text-xs" data-test="inbox-matched-outbox">
                <span class="text-success-700">{{ t('databox.inbox.matchedTo') }}</span>
                <RouterLink
                  v-if="matchedTaxSubmissionLink(m)"
                  :to="matchedTaxSubmissionLink(m)!"
                  class="ml-1 break-words text-primary-700 hover:underline"
                >{{ m.matched_outbox_subject || t('databox.inbox.matchedSubmission') }}</RouterLink>
                <button
                  v-else
                  type="button"
                  class="ml-1 cursor-pointer break-words text-left text-primary-700 hover:underline"
                  @click="showMatchedOutbox(m)"
                >{{ m.matched_outbox_subject || t('databox.inbox.matchedSubmission') }}</button>
              </div>

              <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
                <div>
                  <dt class="text-xs uppercase text-neutral-400">{{ t('databox.inbox.deliveredAt') }}</dt>
                  <dd class="mt-1 break-words">{{ formatDateTime(m.delivered_at) }}</dd>
                </div>
                <div>
                  <dt class="text-xs uppercase text-neutral-400">{{ t('databox.inbox.messageId') }}</dt>
                  <dd class="mt-1 break-all font-mono text-xs" data-test="inbox-mobile-message-id">{{ m.external_message_id }}</dd>
                </div>
                <div>
                  <dt class="text-xs uppercase text-neutral-400">{{ t('databox.delivery.column') }}</dt>
                  <dd v-if="m.classification === 'delivery_receipt'" class="mt-1 text-xs text-neutral-500">
                    {{ t('databox.delivery.notApplicable') }}
                  </dd>
                  <dd v-else class="mt-1">
                    <span class="rounded-full px-2 py-0.5 text-xs" :class="deliveryTone(m.delivery_basis)">
                      {{ t(`databox.delivery.basis.${m.delivery_basis ?? 'unknown'}`) }}
                    </span>
                    <div v-if="m.delivered_on" class="mt-1 text-xs text-neutral-600">
                      {{ t('databox.delivery.deliveredOn', { date: m.delivered_on }) }}
                    </div>
                    <div v-else-if="m.fiction_due_on" class="mt-1 text-xs text-neutral-500">
                      {{ t('databox.delivery.fictionDueOn', { date: m.fiction_due_on }) }}
                    </div>
                    <div v-if="m.delivery_note" class="mt-1 break-words text-xs text-neutral-500">
                      {{ m.delivery_note }}
                    </div>
                  </dd>
                </div>
              </dl>

              <div class="mt-4 flex flex-wrap gap-2">
                <RouterLink
                  v-if="m.document_id"
                  :to="{ name: 'document-detail', params: { id: m.document_id } }"
                  :class="btnOutlineSm('primary')"
                  data-test="inbox-mobile-open-message"
                  @click="openInboxMessage(m)"
                >
                  <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.doc" />
                  </svg>
                  {{ t('databox.inbox.openMessage') }}
                </RouterLink>
                <span
                  v-else-if="m.local_content_state === 'purged'"
                  class="inline-flex h-7 items-center rounded-full bg-neutral-100 px-2 text-xs text-neutral-600"
                >
                  {{ t('databox.inbox.privacy.contentPurged') }}
                </span>
                <span
                  v-else-if="m.local_content_state === 'purging'"
                  class="inline-flex h-7 items-center rounded-full bg-warning-50 px-2 text-xs text-warning-700 dark:bg-warning-900/30 dark:text-warning-200"
                >
                  {{ t('databox.inbox.privacy.contentPurging') }}
                </span>
                <button
                  v-if="inboxSupportsCategories"
                  type="button"
                  :class="btnOutlineSm('neutral')"
                  data-test="inbox-reassign"
                  @click="startAssign(m)"
                >
                  <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.tag" />
                  </svg>
                  {{ t('databox.inboxBrowse.reassign') }}
                </button>
                <button
                  v-if="inboxSupportsCategories"
                  type="button"
                  :class="btnOutlineSm('neutral')"
                  :disabled="readBusyId === m.id"
                  data-test="inbox-toggle-read"
                  @click="setInboxRead(m, !m.read_at)"
                >
                  <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" :d="m.read_at ? ICONS.eyeOff : ICONS.eye" />
                  </svg>
                  {{ m.read_at ? t('databox.inboxBrowse.markUnread') : t('databox.inboxBrowse.markRead') }}
                </button>
                <button v-if="canRecordNotice(m)" type="button" :class="btnOutlineSm('warning')" @click="startNoticeFromMessage(m)">
                  <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.bell" />
                  </svg>
                  {{ t('databox.notices.recordFromMessage') }}
                </button>
                <button
                  v-if="canReprocess(m)"
                  type="button"
                  :class="btnOutlineSm('neutral')"
                  :disabled="reprocessBusyId === m.id"
                  :title="t('databox.inbox.reprocessHint')"
                  data-test="inbox-reprocess"
                  @click="reprocessInboxMessage(m)"
                >
                  <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" />
                  </svg>
                  {{ t(reprocessBusyId === m.id
                    ? 'databox.inbox.reprocessing'
                    : 'databox.inbox.reprocess') }}
                </button>
                <button
                  v-if="canManageInboxPrivacy(m) && inboxVisibility === 'active'"
                  type="button"
                  :class="btnOutlineSm('neutral')"
                  :disabled="privacyBusyId === m.id"
                  data-test="inbox-hide"
                  @click="hideInboxMessage(m)"
                >
                  <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.archive" />
                  </svg>
                  {{ t('databox.inbox.privacy.hide') }}
                </button>
                <button
                  v-if="canManageInboxPrivacy(m) && inboxVisibility === 'hidden'"
                  type="button"
                  :class="btnOutlineSm('neutral')"
                  :disabled="privacyBusyId === m.id"
                  data-test="inbox-restore"
                  @click="restoreInboxMessage(m)"
                >
                  <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" />
                  </svg>
                  {{ t('databox.inbox.privacy.restore') }}
                </button>
                <button
                  v-if="canManageInboxPrivacy(m) && m.local_content_state !== 'purged'"
                  type="button"
                  :class="btnOutlineSm('danger')"
                  :disabled="privacyBusyId === m.id"
                  data-test="inbox-purge-content"
                  @click="purgeInboxLocalContent(m)"
                >
                  <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" />
                  </svg>
                  {{ t(m.local_content_state === 'purging'
                    ? 'databox.inbox.privacy.purgeRetry'
                    : 'databox.inbox.privacy.purge') }}
                </button>
              </div>
            </article>
          </div>

          <div class="hidden overflow-x-auto md:block">
            <table v-if="inbox.length" class="w-full text-sm">
              <thead>
                <tr class="text-left text-xs uppercase text-neutral-400">
                  <SortableTh :label="t('databox.inbox.subject')" sort-key="subject" :sort="inboxSort" @toggle="toggleInboxSortColumn" />
                  <SortableTh :label="t('databox.inbox.sender')" sort-key="sender" :sort="inboxSort" @toggle="toggleInboxSortColumn" />
                  <SortableTh
                    v-if="inboxSupportsCategories"
                    :label="t('databox.inboxBrowse.category')"
                    sort-key="category"
                    :sort="inboxSort"
                    @toggle="toggleInboxSortColumn"
                  />
                  <th class="px-3 py-2">{{ t('databox.inbox.classification') }}</th>
                  <SortableTh :label="t('databox.inbox.deliveredAt')" sort-key="delivered" :sort="inboxSort" @toggle="toggleInboxSortColumn" />
                  <th class="px-3 py-2">{{ t('databox.delivery.column') }}</th>
                  <th class="px-3 py-2"></th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="m in inbox"
                  :key="m.id"
                  class="border-t border-neutral-100 align-top"
                  :class="isInboxUnread(m) ? 'bg-primary-50/40 dark:bg-primary-900/10' : ''"
                  data-test="inbox-desktop-row"
                >
                  <td class="px-3 py-2">
                    <div class="break-words" :class="isInboxUnread(m) ? 'font-semibold' : ''">
                      <span
                        v-if="isInboxUnread(m)"
                        class="mr-1 inline-block h-2 w-2 rounded-full bg-primary-600 align-middle"
                        :title="t('databox.inboxBrowse.unread')"
                      />
                      {{ m.subject ?? '—' }}
                    </div>
                    <div class="mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-xs text-neutral-500">
                      <span class="break-all font-mono" data-test="inbox-desktop-message-id">{{ m.external_message_id }}</span>
                      <span v-if="m.attachment_count">{{ t('databox.inboxBrowse.attachments', { count: m.attachment_count }) }}</span>
                      <span v-if="m.sender_ref_number" class="break-all">{{ t('databox.inboxBrowse.refNumber', { ref: m.sender_ref_number }) }}</span>
                      <span v-if="m.recipient_ref_number" class="break-all">{{ t('databox.inboxBrowse.recipientRefNumber', { ref: m.recipient_ref_number }) }}</span>
                      <span v-if="m.sender_ident" class="break-all">{{ t('databox.inboxBrowse.fileMark', { mark: m.sender_ident }) }}</span>
                    </div>
                  </td>
                  <td class="px-3 py-2">
                    <button
                      v-if="inboxSupportsCategories && m.sender_box_id"
                      type="button"
                      class="cursor-pointer text-left hover:text-primary-700 hover:underline"
                      @click="applyInboxFilters({ sender: m.sender_box_id })"
                    >{{ m.sender_name ?? m.sender_box_id }}</button>
                    <span v-else>{{ m.sender_name ?? m.sender_box_id ?? '—' }}</span>
                  </td>
                  <td v-if="inboxSupportsCategories" class="px-3 py-2">
                    <span
                      v-if="inboxMessageCategory(m)"
                      class="whitespace-nowrap rounded-full px-2 py-0.5 text-xs"
                      :class="inboxCategoryTone(inboxMessageCategory(m)?.code)"
                      :title="m.category_source ? t(`databox.inboxBrowse.categorySource.${m.category_source}`) : undefined"
                      data-test="inbox-category-badge"
                    >{{ inboxCategoryLabel(inboxMessageCategory(m), t) }}</span>
                  </td>
                  <td class="px-3 py-2">
                    <span
                      class="rounded-full px-2 py-0.5 text-xs"
                      :class="m.classification === 'unclassified'
                        ? 'bg-neutral-100 text-neutral-600'
                        : 'bg-primary-50 text-primary-700 dark:bg-primary-900/30 dark:text-primary-200'"
                    >
                      {{ t(`databox.classification.${m.classification}`) }}
                    </span>
                    <div v-if="!auth.payrollModuleDisabled && m.matched_payroll_submission_id" class="mt-1 text-xs text-success-700" data-test="inbox-matched-jmhz">
                      <RouterLink v-if="matchedJmhzLink(m)" :to="matchedJmhzLink(m)!" class="text-primary-700 hover:underline">
                        {{ t('databox.inbox.matchedJmhz') }}
                      </RouterLink>
                      <span v-else>{{ t('databox.inbox.matchedJmhz') }}</span>
                    </div>
                    <div v-else-if="m.matched_outbox_id !== null" class="mt-1 max-w-[14rem] text-xs" data-test="inbox-matched-outbox">
                      <span class="text-success-700">{{ t('databox.inbox.matchedTo') }}</span>
                      <RouterLink
                        v-if="matchedTaxSubmissionLink(m)"
                        :to="matchedTaxSubmissionLink(m)!"
                        class="block break-words text-primary-700 hover:underline"
                      >{{ m.matched_outbox_subject || t('databox.inbox.matchedSubmission') }}</RouterLink>
                      <button
                        v-else
                        type="button"
                        class="block cursor-pointer break-words text-left text-primary-700 hover:underline"
                        @click="showMatchedOutbox(m)"
                      >{{ m.matched_outbox_subject || t('databox.inbox.matchedSubmission') }}</button>
                    </div>
                  </td>
                  <td class="whitespace-nowrap px-3 py-2">{{ formatDateTime(m.delivered_at) }}</td>
                  <!--
                    Rozhodný den doručení. Odznak nikdy neříká jen „doručeno" —
                    u fikce i u běžící lhůty musí být poznat, čím je to podložené,
                    protože od toho dne běží navazující lhůty.
                  -->
                  <td v-if="m.classification === 'delivery_receipt'" class="px-3 py-2 text-xs text-neutral-500">
                    <!--
                      Doručenka popisuje NAŠE odeslané podání, ne zprávu doručovanou
                      nám. Fikce doručení se na ni nevztahuje, takže tu odznak
                      „doručení neznáme" nemá co dělat — nebylo by co znát.
                    -->
                    {{ t('databox.delivery.notApplicable') }}
                  </td>
                  <td v-else class="px-3 py-2">
                    <span class="rounded-full px-2 py-0.5 text-xs" :class="deliveryTone(m.delivery_basis)">
                      {{ t(`databox.delivery.basis.${m.delivery_basis ?? 'unknown'}`) }}
                    </span>
                    <div v-if="m.delivered_on" class="mt-1 text-xs text-neutral-600">
                      {{ t('databox.delivery.deliveredOn', { date: m.delivered_on }) }}
                    </div>
                    <div v-else-if="m.fiction_due_on" class="mt-1 text-xs text-neutral-500">
                      {{ t('databox.delivery.fictionDueOn', { date: m.fiction_due_on }) }}
                    </div>
                    <div v-if="m.delivery_note" class="mt-1 max-w-md text-xs text-neutral-500">
                      {{ m.delivery_note }}
                    </div>
                  </td>
                  <td class="px-3 py-2">
                    <div class="flex flex-wrap gap-2">
                      <RouterLink
                        v-if="m.document_id"
                        :to="{ name: 'document-detail', params: { id: m.document_id } }"
                        :class="btnOutlineSm('primary')"
                        data-test="inbox-desktop-open-message"
                        @click="openInboxMessage(m)"
                      >
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.doc" />
                        </svg>
                        {{ t('databox.inbox.openMessage') }}
                      </RouterLink>
                      <span
                        v-else-if="m.local_content_state === 'purged'"
                        class="inline-flex h-7 items-center rounded-full bg-neutral-100 px-2 text-xs text-neutral-600"
                      >
                        {{ t('databox.inbox.privacy.contentPurged') }}
                      </span>
                      <span
                        v-else-if="m.local_content_state === 'purging'"
                        class="inline-flex h-7 items-center rounded-full bg-warning-50 px-2 text-xs text-warning-700 dark:bg-warning-900/30 dark:text-warning-200"
                      >
                        {{ t('databox.inbox.privacy.contentPurging') }}
                      </span>
                      <button
                        v-if="inboxSupportsCategories"
                        type="button"
                        :class="btnOutlineSm('neutral')"
                        data-test="inbox-reassign"
                        @click="startAssign(m)"
                      >
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.tag" />
                        </svg>
                        {{ t('databox.inboxBrowse.reassign') }}
                      </button>
                      <button
                        v-if="inboxSupportsCategories"
                        type="button"
                        :class="btnOutlineSm('neutral')"
                        :disabled="readBusyId === m.id"
                        data-test="inbox-toggle-read"
                        @click="setInboxRead(m, !m.read_at)"
                      >
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" :d="m.read_at ? ICONS.eyeOff : ICONS.eye" />
                        </svg>
                        {{ m.read_at ? t('databox.inboxBrowse.markUnread') : t('databox.inboxBrowse.markRead') }}
                      </button>
                      <button v-if="canRecordNotice(m)" type="button" :class="btnOutlineSm('warning')" @click="startNoticeFromMessage(m)">
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.bell" />
                        </svg>
                        {{ t('databox.notices.recordFromMessage') }}
                      </button>
                      <button
                        v-if="canReprocess(m)"
                        type="button"
                        :class="btnOutlineSm('neutral')"
                        :disabled="reprocessBusyId === m.id"
                        :title="t('databox.inbox.reprocessHint')"
                        data-test="inbox-reprocess"
                        @click="reprocessInboxMessage(m)"
                      >
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" />
                        </svg>
                        {{ t(reprocessBusyId === m.id
                          ? 'databox.inbox.reprocessing'
                          : 'databox.inbox.reprocess') }}
                      </button>
                      <button
                        v-if="canManageInboxPrivacy(m) && inboxVisibility === 'active'"
                        type="button"
                        :class="btnOutlineSm('neutral')"
                        :disabled="privacyBusyId === m.id"
                        data-test="inbox-hide"
                        @click="hideInboxMessage(m)"
                      >
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.archive" />
                        </svg>
                        {{ t('databox.inbox.privacy.hide') }}
                      </button>
                      <button
                        v-if="canManageInboxPrivacy(m) && inboxVisibility === 'hidden'"
                        type="button"
                        :class="btnOutlineSm('neutral')"
                        :disabled="privacyBusyId === m.id"
                        data-test="inbox-restore"
                        @click="restoreInboxMessage(m)"
                      >
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" />
                        </svg>
                        {{ t('databox.inbox.privacy.restore') }}
                      </button>
                      <button
                        v-if="canManageInboxPrivacy(m) && m.local_content_state !== 'purged'"
                        type="button"
                        :class="btnOutlineSm('danger')"
                        :disabled="privacyBusyId === m.id"
                        data-test="inbox-purge-content"
                        @click="purgeInboxLocalContent(m)"
                      >
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" />
                        </svg>
                        {{ t(m.local_content_state === 'purging'
                          ? 'databox.inbox.privacy.purgeRetry'
                          : 'databox.inbox.privacy.purge') }}
                      </button>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <PaginationBar
            v-if="inboxTotal > inboxPageSize"
            data-test="inbox-pagination"
            :page="inboxPage"
            :per-page="inboxPageSize"
            :total="inboxTotal"
            @update:page="goToInboxPage"
          />
        </div>
      </div>

      <div class="flex flex-wrap gap-2">
        <button type="button" :class="btnOutline('neutral')" :disabled="saving" @click="refreshDelivery">
          <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" />
          </svg>
          {{ t('databox.delivery.refresh') }}
        </button>
      </div>
      <details class="text-sm" data-test="databox-explain">
        <summary class="cursor-pointer select-none text-xs font-medium text-neutral-500">{{ t('databox.explain_toggle') }}</summary>
        <p class="mt-1 text-sm text-neutral-500">{{ t('databox.delivery.explain') }}</p>
      </details>
      <p class="text-sm text-neutral-500">
        {{ t('databox.inbox.manualOnly') }}
      </p>

      <div class="rounded-lg border border-neutral-200 bg-surface p-4 shadow-sm">
        <h2 class="font-medium text-neutral-900">{{ t('databox.inbox.privacy.title') }}</h2>
        <details class="text-sm" data-test="databox-explain">
          <summary class="cursor-pointer select-none text-xs font-medium text-neutral-500">{{ t('databox.explain_toggle') }}</summary>
          <p class="mt-1 max-w-4xl text-sm text-neutral-500">{{ t('databox.inbox.privacy.description') }}</p>
        </details>
      </div>

      <div class="min-w-0 rounded-lg border border-neutral-200 bg-surface p-4 shadow-sm">
        <h2 class="font-medium text-neutral-900">{{ t('databox.inbox.archive.title') }}</h2>
        <details class="text-sm" data-test="databox-explain">
          <summary class="cursor-pointer select-none text-xs font-medium text-neutral-500">{{ t('databox.explain_toggle') }}</summary>
          <p class="mt-1 text-sm text-neutral-500">{{ t('databox.inbox.archive.description') }}</p>
        </details>
        <div class="mt-4 flex flex-wrap items-end gap-3">
          <label class="min-w-[16rem] flex-1">
            <span class="mb-1 block text-sm font-medium">{{ t('databox.inbox.archive.folder') }}</span>
            <select v-model="selectedInboxArchiveFolderId" class="form-select w-full" data-test="inbox-archive-folder">
              <option value="">{{ t('databox.inbox.archive.root') }}</option>
              <option v-for="folder in inboxArchiveFolderOptions" :key="folder.id" :value="folder.id">
                {{ folder.label }}
              </option>
            </select>
          </label>
          <button type="button" :class="btnOutline('primary')" :disabled="saving" data-test="inbox-archive-save" @click="saveInboxArchiveFolder">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" />
            </svg>
            {{ t('databox.inbox.archive.save') }}
          </button>
        </div>
        <p class="mt-2 text-xs text-neutral-500">{{ t('databox.inbox.archive.pathHint') }}</p>
      </div>

      <InboxCategoryManager
        v-if="categoryManagerOpen"
        :senders="inboxSenders"
        @close="categoryManagerOpen = false"
        @changed="reloadInbox"
      />

      <Modal
        v-if="assignTarget"
        :title="t('databox.inboxBrowse.assign.title')"
        width-class="max-w-lg"
        @close="assignTarget = null"
      >
        <div class="space-y-4" data-test="inbox-assign-modal">
          <p class="break-words text-sm text-neutral-600">
            {{ t('databox.inboxBrowse.assign.message', { subject: assignTarget.subject ?? '—' }) }}
          </p>
          <label class="block">
            <span class="mb-1 block text-sm font-medium">{{ t('databox.inboxBrowse.assign.category') }}</span>
            <select v-model="assignCategoryId" class="form-select w-full" data-test="inbox-assign-category">
              <option v-for="category in inboxCategories" :key="category.id" :value="category.id">
                {{ inboxCategoryLabel(category, t) }}
              </option>
            </select>
          </label>
          <label v-if="assignTarget.sender_box_id" class="flex items-start gap-2 text-sm">
            <input v-model="assignToSender" type="checkbox" class="mt-0.5" data-test="inbox-assign-sender" />
            <span>{{ t('databox.inboxBrowse.assign.applyToSender', { sender: assignTarget.sender_name ?? assignTarget.sender_box_id }) }}</span>
          </label>
        </div>
        <template #footer>
          <div class="flex flex-wrap justify-end gap-2">
            <button type="button" :class="[btnOutline('neutral'), 'whitespace-nowrap']" @click="assignTarget = null">
              <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" />
              </svg>
              {{ t('databox.inboxBrowse.assign.cancel') }}
            </button>
            <button
              type="button"
              :class="[btnFilled('primary'), 'whitespace-nowrap']"
              :disabled="assignBusy || assignCategoryId === ''"
              data-test="inbox-assign-save"
              @click="saveAssign"
            >
              <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.tag" />
              </svg>
              {{ t('databox.inboxBrowse.assign.save') }}
            </button>
          </div>
        </template>
      </Modal>
    </section>

    <!-- ─────────────── Výzvy k odstranění vad (§ 74 DŘ) ─────────────── -->
    <section v-else-if="tab === 'notices'" class="space-y-4">
      <div class="rounded-lg border border-neutral-200 bg-surface p-4 text-sm">
        <h2 class="mb-1 font-medium">{{ t('databox.notices.title') }}</h2>
        <details class="text-sm" data-test="databox-explain">
          <summary class="cursor-pointer select-none text-xs font-medium text-neutral-500">{{ t('databox.explain_toggle') }}</summary>
          <p class="mt-1 text-neutral-500">{{ t('databox.notices.intro') }}</p>
        </details>
      </div>

      <!-- Prázdno není „nic nepřišlo" a tahle věta to musí říct nahlas. -->
      <div
        v-if="noticesHint"
        class="rounded-lg border p-3 text-sm"
        :class="noticesSupported
          ? 'border-neutral-200 bg-neutral-50 text-neutral-600'
          : 'border-warning-500/50 bg-warning-50 text-warning-800 dark:text-warning-200'"
      >
        {{ noticesHint }}
      </div>

      <div class="rounded-lg border border-neutral-200 bg-surface p-4">
        <h3 class="mb-3 font-medium">{{ t('databox.notices.addTitle') }}</h3>
        <div class="grid gap-3 sm:grid-cols-2">
          <label class="block">
            <span class="mb-1 block text-sm">{{ t('databox.notices.reference') }}</span>
            <input v-model="noticeForm.notice_reference" type="text" class="form-input w-full" />
          </label>
          <label class="block">
            <span class="mb-1 block text-sm">{{ t('databox.notices.ground') }}</span>
            <select v-model="noticeForm.defect_ground" class="form-select w-full">
              <option value="unknown">{{ t('databox.notices.grounds.unknown') }}</option>
              <option value="a_not_processable">{{ t('databox.notices.grounds.a_not_processable') }}</option>
              <option value="b_no_effects">{{ t('databox.notices.grounds.b_no_effects') }}</option>
              <option value="c_wrong_way">{{ t('databox.notices.grounds.c_wrong_way') }}</option>
              <option value="d_wrong_format">{{ t('databox.notices.grounds.d_wrong_format') }}</option>
            </select>
          </label>
          <label class="block">
            <span class="mb-1 block text-sm">{{ t('databox.notices.deliveredOn') }}</span>
            <DateInput v-model="noticeForm.delivered_on" class="form-input w-full" />
          </label>
          <label class="block">
            <span class="mb-1 block text-sm">{{ t('databox.notices.respondBy') }}</span>
            <DateInput v-model="noticeForm.respond_by_on" class="form-input w-full" />
          </label>
          <label class="block">
            <span class="mb-1 block text-sm">{{ t('databox.notices.periodDays') }}</span>
            <input v-model.number="noticeForm.stated_period_days" type="number" min="1" max="366" class="form-input w-full" />
          </label>
          <label class="block sm:col-span-2">
            <span class="mb-1 block text-sm">{{ t('databox.notices.note') }}</span>
            <input v-model="noticeForm.note" type="text" class="form-input w-full" />
          </label>
        </div>
        <p class="mt-2 text-sm text-neutral-500">{{ t('databox.notices.deadlineHint') }}</p>
        <div class="mt-4 flex justify-end">
          <button type="button" :class="btnFilled('primary')" :disabled="saving" @click="submitNotice">
            {{ t('databox.notices.save') }}
          </button>
        </div>
      </div>

      <EmptyState v-if="!loading && notices.length === 0" icon="inbox" :title="t('databox.notices.empty')" />

      <div v-for="n in notices" :key="n.id" class="rounded-lg border border-neutral-200 bg-surface p-4">
        <div class="flex flex-wrap items-center gap-2">
          <span class="rounded-full px-2 py-0.5 text-xs" :class="noticeTone(n)">
            {{ t(`databox.notices.statuses.${n.assessment.status}`) }}
          </span>
          <span class="rounded-full bg-neutral-100 px-2 py-0.5 text-xs text-neutral-600">
            {{ t(`databox.notices.grounds.${n.defect_ground}`) }}
          </span>
          <span v-if="n.notice_reference" class="text-sm font-medium">{{ n.notice_reference }}</span>
        </div>

        <!-- Věta, podle které se dá jednat — ne technický kód stavu. -->
        <p class="mt-2 text-sm">{{ n.assessment.sentence }}</p>

        <div v-if="n.assessment.respond_by_shifted" class="mt-1 text-xs text-neutral-500">
          {{ t('databox.notices.shifted') }}
        </div>
        <div v-if="n.assessment.suspiciously_short_period" class="mt-1 text-xs text-warning-700 dark:text-warning-300">
          {{ t('databox.notices.shortPeriod') }}
        </div>

        <div class="mt-3 flex flex-wrap gap-2">
          <button
            v-if="!n.responded_on && n.status !== 'withdrawn'"
            type="button"
            :class="btnOutlineSm('primary')"
            @click="answerFor = answerFor === n.id ? null : n.id; answerDate = ''"
          >
            {{ t('databox.notices.answer') }}
          </button>
        </div>

        <div v-if="answerFor === n.id" class="mt-3 flex flex-wrap items-end gap-2">
          <label class="block">
            <span class="mb-1 block text-sm">{{ t('databox.notices.answeredOn') }}</span>
            <DateInput v-model="answerDate" class="form-input" />
          </label>
          <button type="button" :class="btnFilled('primary')" :disabled="busyId === n.id" @click="submitAnswer(n)">
            {{ t('databox.notices.answerSave') }}
          </button>
        </div>
      </div>
    </section>

    <!-- ─────────────── Příjemci ─────────────── -->
    <section v-else class="space-y-4">
      <div
        v-if="recipientsWithoutBox.length"
        class="rounded-lg border border-warning-500/50 bg-warning-50 p-3 text-sm text-warning-800 dark:text-warning-200"
      >
        {{ t('databox.recipients.missingBoxIds', { count: recipientsWithoutBox.length }) }}
      </div>
      <p class="text-sm text-neutral-500">{{ t('databox.recipients.taxOfficeHint') }}</p>

      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead>
            <tr class="text-left text-xs uppercase text-neutral-400">
              <th class="py-2 pr-3">{{ t('databox.recipients.name') }}</th>
              <th class="py-2 pr-3">{{ t('databox.recipients.businessId') }}</th>
              <th class="py-2 pr-3">{{ t('databox.recipients.address') }}</th>
              <th class="py-2 pr-3">{{ t('databox.recipients.kind') }}</th>
              <th class="py-2 pr-3">{{ t('databox.recipients.boxId') }}</th>
              <th class="py-2 pr-3">{{ t('databox.recipients.source') }}</th>
              <th class="py-2 pr-3"></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="r in recipients" :key="r.id" class="border-t border-neutral-100">
              <td class="py-2 pr-3">{{ r.name }}</td>
              <td class="py-2 pr-3"><code v-if="r.business_id">{{ r.business_id }}</code><span v-else>—</span></td>
              <td class="max-w-xs py-2 pr-3 text-xs text-neutral-600">{{ r.address ?? '—' }}</td>
              <td class="py-2 pr-3">{{ t(`databox.recipientKind.${r.kind}`) }}</td>
              <td class="py-2 pr-3">
                <code v-if="r.isds_box_id">{{ r.isds_box_id }}</code>
                <span v-else class="text-warning-700 dark:text-warning-300">{{ t('databox.recipients.noBoxId') }}</span>
              </td>
              <td class="py-2 pr-3 max-w-xs truncate">
                <a v-if="r.source_url" :href="r.source_url" target="_blank" rel="noopener" class="text-primary-600 hover:underline">
                  {{ t('databox.recipients.sourceLink') }}
                </a>
                <span v-else>—</span>
              </td>
              <td class="py-2 pr-3">
                <div class="flex flex-wrap gap-2">
                <button
                  type="button"
                  :class="btnOutlineSm('neutral')"
                  :disabled="busyId === r.id"
                  @click="editRecipient(r)"
                >
                  {{ r.is_system
                    ? t('databox.recipients.overrideForCompany')
                    : t('common.edit') }}
                </button>
                <button
                  v-if="!r.is_system"
                  type="button"
                  :class="btnOutlineSm('danger')"
                  :disabled="busyId === r.id"
                  @click="deleteRecipient(r)"
                >
                  {{ t('common.delete') }}
                </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="rounded-lg border border-neutral-200 bg-surface p-4">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
          <h2 class="font-medium">
            {{ recipientEditingDefault
              ? t('databox.recipients.overrideTitle')
              : recipientEditing
                ? t('databox.recipients.editTitle')
                : t('databox.recipients.addTitle') }}
          </h2>
          <button
            v-if="recipientEditing"
            type="button"
            :class="btnOutlineSm('neutral')"
            @click="resetRecipientForm"
          >
            {{ t('databox.recipients.newRecord') }}
          </button>
        </div>
        <p
          v-if="recipientEditingDefault"
          class="mb-3 rounded-lg border border-warning-500/30 bg-warning-50 p-3 text-sm text-warning-800"
        >
          {{ t('databox.recipients.overrideHint') }}
        </p>
        <div class="grid gap-3 sm:grid-cols-2">
          <label class="block">
            <span class="text-sm font-medium">{{ t('databox.recipients.name') }}</span>
            <input
              v-model="recipientName"
              type="text"
              class="form-input mt-1 w-full"
              @input="recipientCodeSlug.fromName(($event.target as HTMLInputElement).value)"
            />
          </label>
          <label class="block">
            <span class="text-sm font-medium">{{ t('databox.recipients.code') }}</span>
            <input
              v-model="recipientCode"
              type="text"
              maxlength="48"
              class="form-input mt-1 w-full font-mono"
              :readonly="recipientEditing"
              @input="recipientCodeSlug.markManual(($event.target as HTMLInputElement).value)"
            />
            <span class="mt-1 block text-xs text-neutral-500">{{ t('databox.recipients.codeHint') }}</span>
          </label>
          <label class="block">
            <span class="text-sm font-medium">{{ t('databox.recipients.businessId') }}</span>
            <input v-model="recipientBusinessId" type="text" inputmode="numeric" maxlength="8" class="form-input mt-1 w-full" />
          </label>
          <label class="block">
            <span class="text-sm font-medium">{{ t('databox.recipients.address') }}</span>
            <input v-model="recipientAddress" type="text" maxlength="500" class="form-input mt-1 w-full" />
          </label>
          <label class="block">
            <span class="text-sm font-medium">{{ t('databox.recipients.kind') }}</span>
            <select v-model="recipientKind" class="form-select mt-1 w-full">
              <option value="tax_office">{{ t('databox.recipientKind.tax_office') }}</option>
              <option value="cssz">{{ t('databox.recipientKind.cssz') }}</option>
              <option value="health_insurer">{{ t('databox.recipientKind.health_insurer') }}</option>
              <option value="other">{{ t('databox.recipientKind.other') }}</option>
            </select>
          </label>
          <label class="block">
            <span class="text-sm font-medium">{{ t('databox.recipients.boxId') }}</span>
            <input v-model="recipientBoxId" type="text" maxlength="7" class="form-input mt-1 w-full" />
          </label>
          <label class="block sm:col-span-2">
            <span class="text-sm font-medium">{{ t('databox.recipients.source') }}</span>
            <input v-model="recipientSource" type="url" class="form-input mt-1 w-full" />
            <span class="mt-1 block text-xs text-neutral-500">
              {{ t('databox.recipients.sourceHint') }}
            </span>
          </label>
        </div>
      </div>

      <div class="sticky bottom-[var(--app-footer-height,0px)] flex flex-wrap justify-end gap-2 border-t border-neutral-200 bg-surface/95 py-3">
        <button type="button" :class="btnFilled('primary')" :disabled="saving" @click="saveRecipient">
          <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" />
          </svg>
          {{ t('common.save') }}
        </button>
      </div>
    </section>
  </div>
</template>
