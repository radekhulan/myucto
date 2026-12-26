<script setup lang="ts">
import { ref, reactive, onMounted, computed, watch, onBeforeUnmount } from 'vue'
import { useI18n } from 'vue-i18n'
import { integrationsApi,
  type IdokladCredentialsStatus, type FakturoidCredentialsStatus,
  type ImportJob,
  type AiProvider, type AiDataRegion, type AiCredentialsResponse, type AiCredentialsPayload,
  type AiEffort, type AiBulkResult, type CloudModelProvider } from '@/api/integrations'
import { aiProviderBadge } from './aiProviderBadge'
import { settingsApi, type AiAssistSettings, type AiAssistScope } from '@/api/settings'
import { useSupplierStore } from '@/stores/supplier'
import { useAuthStore } from '@/stores/auth'
import { useRoute, useRouter } from 'vue-router'
import { resolveIntegrationTab, type IntegrationTab } from '@/config/integrationTabs'
import { manualHelpHref } from '@/config/manualChapters'
import { useToast } from '@/composables/useToast'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { useSessionAwarePolling } from '@/composables/useSessionAwarePolling'
import OllamaProviderFields from '@/components/admin/OllamaProviderFields.vue'
import ImportJobReport from '@/components/admin/ImportJobReport.vue'
import WebhookSettings from '@/components/admin/WebhookSettings.vue'

const { t } = useI18n()
const toast = useToast()
const suppliers = useSupplierStore()
const auth = useAuthStore()

const tabs = computed<IntegrationTab[]>(() => auth.canManageWebhooks
  ? ['ai', 'webhooks', 'fakturoid', 'idoklad']
  : ['ai', 'fakturoid', 'idoklad'])
const route = useRoute()
const router = useRouter()
const activeTab = computed(() => resolveIntegrationTab(route.query.tab, auth.canManageWebhooks))
const webhookTemplateId = computed(() => {
  const value = route.query.template
  if (typeof value !== 'string' || !/^[1-9][0-9]*$/.test(value)) return null
  const id = Number(value)
  return Number.isSafeInteger(id) ? id : null
})
const webhookHelpHref = computed(() => manualHelpHref(
  route.path,
  'webhooks',
  auth.domainContext?.locked ? auth.domainContext.canonical_base_url : null,
))

function selectTab(value: IntegrationTab) {
  if (value !== activeTab.value) {
    void router.replace({ query: { ...route.query, tab: value } })
  }
}

// ── iDoklad credentials state ─────────────────────────────────────────
const idokladStatus = ref<IdokladCredentialsStatus | null>(null)
const idokladClientId = ref('')
const idokladClientSecret = ref('')
const idokladSaving = ref(false)
const idokladTestMsg = ref<{ ok: boolean; text: string } | null>(null)
const showSecret = ref(false)

async function loadIdokladStatus() {
  try {
    idokladStatus.value = await integrationsApi.getIdokladCreds()
    if (idokladStatus.value?.client_id) idokladClientId.value = idokladStatus.value.client_id
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

async function saveIdokladCreds() {
  if (!idokladClientId.value || !idokladClientSecret.value) {
    toast.error('Vyplň oboje pole (client_id i client_secret).')
    return
  }
  idokladSaving.value = true
  idokladTestMsg.value = null
  try {
    const r = await integrationsApi.setIdokladCreds(idokladClientId.value, idokladClientSecret.value)
    if (r.test_ok) {
      idokladTestMsg.value = { ok: true, text: t('integrations.idoklad.test_success') }
      idokladClientSecret.value = ''  // clear sensitive field
      await loadIdokladStatus()
    } else {
      idokladTestMsg.value = { ok: false, text: r.test_error || 'Test connectivity selhal' }
    }
  } catch (e) {
    idokladTestMsg.value = { ok: false, text: apiErrorMessage(e) }
  } finally {
    idokladSaving.value = false
  }
}

async function deleteIdokladCreds() {
  if (!confirm(t('integrations.idoklad.delete_confirm'))) return
  try {
    await integrationsApi.deleteIdokladCreds()
    idokladStatus.value = null
    idokladClientId.value = ''
    idokladClientSecret.value = ''
    idokladTestMsg.value = null
    toast.success(t('integrations.idoklad.deleted'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

// ── iDoklad import job state ──────────────────────────────────────────
const startParams = ref({
  include_bank_accounts: true,
  include_bank_transactions: false,
  include_clients: true,
  include_issued: true,
  include_receipts: true,
  include_proformas: false,
  include_sales_receipts: false,
  include_quotes: false,
  include_received: true,
  incremental: false,
  download_attachments: false,
  dry_run: false,
})
const currentJob = ref<ImportJob | null>(null)
const starting = ref(false)
const polledJobId = ref<number | null>(null)
const jobPollingEnabled = ref(false)

async function startImport() {
  if (starting.value) return
  starting.value = true
  try {
    const r = await integrationsApi.startIdoklad(startParams.value)
    toast.success(t('integrations.idoklad.started', { jobId: r.job_id }))
    pollJob(r.job_id)
  } catch (e: any) {
    toast.error(apiErrorMessage(e))
  } finally {
    starting.value = false
  }
}

function pollJob(jobId: number) {
  polledJobId.value = jobId
  jobPollingEnabled.value = true
}

async function refreshJob(signal: AbortSignal) {
  if (polledJobId.value === null) return
  currentJob.value = await integrationsApi.getJob(polledJobId.value, signal)
  jobPollingEnabled.value = ['queued', 'running'].includes(currentJob.value.status)
}

useSessionAwarePolling(refreshJob, 2000, jobPollingEnabled)

async function cancelImport() {
  if (!currentJob.value) return
  if (!confirm(t('integrations.idoklad.cancel_confirm'))) return
  try {
    await integrationsApi.cancelJob(currentJob.value.id)
    toast.success(t('integrations.idoklad.cancel_requested'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

async function deleteImport() {
  if (!currentJob.value) return
  if (!confirm(t('integrations.idoklad.delete_confirm'))) return
  try {
    await integrationsApi.deleteJob(currentJob.value.id)
    jobPollingEnabled.value = false
    polledJobId.value = null
    currentJob.value = null
    toast.success(t('integrations.idoklad.deleted'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

const isJobRunning = computed(() =>
  currentJob.value && ['queued', 'running'].includes(currentJob.value.status)
)

const progressPercent = computed(() => {
  if (!currentJob.value || !currentJob.value.total_items) return null
  return Math.round((currentJob.value.processed / currentJob.value.total_items) * 100)
})

// ── Fakturoid credentials state ───────────────────────────────────────
// Dva paralelní auth flow (issue #31):
//   - Legacy BasicAuth  : slug + email + api_key (starší účty, deprecated 2024)
//   - OAuth2 Client Cred: slug + client_id + client_secret (nové účty)
// User vyplní jeden z bloků (nebo oba — OAuth2 má pak prioritu při requestech).
const fakStatus = ref<FakturoidCredentialsStatus | null>(null)
const fakAuthMode = ref<'oauth2' | 'basic'>('oauth2')
const fakSlug = ref('')
const fakEmail = ref('')
const fakApiKey = ref('')
const fakClientId = ref('')
const fakClientSecret = ref('')
const fakSaving = ref(false)
const fakShowKey = ref(false)
const fakShowSecret = ref(false)
const fakTestMsg = ref<{ ok: boolean; text: string } | null>(null)

const fakStartParams = ref({
  include_clients: true,
  include_issued: true,
  include_received: true,
  incremental: false,
  download_attachments: false,
  dry_run: false,
})
const fakStarting = ref(false)

async function loadFakStatus() {
  try {
    fakStatus.value = await integrationsApi.getFakturoidCreds()
    if (fakStatus.value?.slug) fakSlug.value = fakStatus.value.slug
    if (fakStatus.value?.email) fakEmail.value = fakStatus.value.email
    if (fakStatus.value?.client_id) fakClientId.value = fakStatus.value.client_id
    // Auto-pick aktivní auth mode pro úpravu (OAuth2 priorita)
    if (fakStatus.value?.auth_mode) fakAuthMode.value = fakStatus.value.auth_mode
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

async function saveFakCreds() {
  if (!fakSlug.value) {
    toast.error(t('integrations.fakturoid.slug_required'))
    return
  }
  if (fakAuthMode.value === 'oauth2') {
    if (!fakClientId.value || !fakClientSecret.value) {
      toast.error(t('integrations.fakturoid.oauth_required'))
      return
    }
  } else {
    if (!fakEmail.value || !fakApiKey.value) {
      toast.error(t('integrations.fakturoid.basic_required'))
      return
    }
  }
  fakSaving.value = true
  fakTestMsg.value = null
  try {
    const payload = fakAuthMode.value === 'oauth2'
      ? { slug: fakSlug.value, client_id: fakClientId.value, client_secret: fakClientSecret.value }
      : { slug: fakSlug.value, email: fakEmail.value, api_key: fakApiKey.value }
    const r = await integrationsApi.setFakturoidCreds(payload)
    if (r.test_ok) {
      fakTestMsg.value = { ok: true, text: t('integrations.fakturoid.test_success', { name: r.account_name || '' }) }
      fakApiKey.value = ''
      fakClientSecret.value = ''
      await loadFakStatus()
    } else {
      fakTestMsg.value = { ok: false, text: r.test_error || 'Test connectivity selhal' }
    }
  } catch (e) {
    fakTestMsg.value = { ok: false, text: apiErrorMessage(e) }
  } finally {
    fakSaving.value = false
  }
}

async function deleteFakCreds() {
  if (!confirm(t('integrations.fakturoid.delete_confirm'))) return
  try {
    await integrationsApi.deleteFakturoidCreds()
    fakStatus.value = null
    fakSlug.value = ''
    fakEmail.value = ''
    fakApiKey.value = ''
    fakClientId.value = ''
    fakClientSecret.value = ''
    fakTestMsg.value = null
    toast.success(t('integrations.fakturoid.deleted'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

async function startFakImport() {
  if (fakStarting.value) return
  fakStarting.value = true
  try {
    const r = await integrationsApi.startFakturoid(fakStartParams.value)
    toast.success(t('integrations.idoklad.started', { jobId: r.job_id }))
    pollJob(r.job_id)
  } catch (e: any) {
    toast.error(apiErrorMessage(e))
  } finally {
    fakStarting.value = false
  }
}

// ── AI extrakční brána (Epic F7) — 4 provideři + EU rezidence ─────────
// Nastavení brány (provideři, klíče, DPA, rozsah) zůstává tady v adminu;
// samotný AI import přijatých faktur je vytažený na /purchase-invoices/ai-import (§12b).
const ALL_PROVIDERS: AiProvider[] = ['anthropic', 'azure_openai', 'openai', 'gemini', 'ollama']
const RECOMMENDED_PROVIDER: AiProvider = 'anthropic'
const PROVIDER_KEY_URLS: Record<AiProvider, string> = {
  anthropic: 'https://platform.claude.com/settings/keys',
  azure_openai: 'https://portal.azure.com/#create/Microsoft.CognitiveServicesOpenAI',
  openai: 'https://platform.openai.com/api-keys',
  gemini: 'https://aistudio.google.com/app/apikey',
  ollama: 'https://ollama.com/download',
}

const aiCreds = ref<AiCredentialsResponse | null>(null)
const aiProvider = ref<AiProvider>('anthropic')   // aktivní provider tenanta (non-secret)
const aiRegion = ref<AiDataRegion>('us')
const aiEuRequired = ref(false)
const aiSavingSelection = ref(false)
let aiContextVersion = 0
onBeforeUnmount(() => {
  aiContextVersion++
  clearModelCatalog()
})
const clientAiEnabled = ref(false)
const clientAiMonthlyLimit = ref(100)
const validClientAiLimit = computed(() => Number.isInteger(clientAiMonthlyLimit.value) && clientAiMonthlyLimit.value >= 0 && clientAiMonthlyLimit.value <= 100000)
const clientAiSaving = ref(false)
const aiAssist = ref<AiAssistSettings | null>(null)
const aiAssistEnabled = ref(false)
const aiAssistScopes = ref<AiAssistScope[]>([])
const aiAssistDpa = ref(false)
const aiAssistSaving = ref(false)

// per-provider credential form (klíč WRITE-ONLY — nikdy neecho)
const credForm = reactive({
  api_key: '', default_model: '', clear_api_key: false,
  endpoint: '', deployment: '', api_version: '',   // azure_openai
  base_url: '',                                     // openai
  workspace_id: '',                                 // anthropic
})
const credShowKey = ref(false)
// Ladění extrakce (per tenant, ne per provider) — poznámky do promptu + rychle/přesně.
const aiNotes = ref('')
const aiEffort = ref<AiEffort>('default')
const aiTuningSaving = ref(false)
const aiTuningMsg = ref<{ ok: boolean; text: string } | null>(null)
const aiNotesMax = computed(() => aiCreds.value?.ai_extraction_notes_max ?? 2000)
const aiEffortOptions = computed<AiEffort[]>(() => aiCreds.value?.ai_efforts ?? ['default', 'fast', 'accurate'])
const aiTuningDirty = computed(() =>
  aiNotes.value !== (aiCreds.value?.ai_extraction_notes ?? '')
  || aiEffort.value !== (aiCreds.value?.ai_effort ?? 'default'))
const credSaving = ref(false)
const credTesting = ref(false)
const credTestMsg = ref<{ ok: boolean; text: string } | null>(null)
// „Uložit nastavení do všech firem" — výchozí VYPNUTO; po zapnutí jen do firem bez
// funkční AI, aby hromadné uložení nikdy nepřepsalo klíč, který jinde už funguje.
const bulkApply = ref(false)
const bulkOnlyUnconfigured = ref(true)
const bulkResult = ref<AiBulkResult | null>(null)

const providerInfo = computed(() => aiCreds.value?.providers?.[aiProvider.value])
const catalogModels = ref<string[] | null>(null)
const catalogLoading = ref(false)
const catalogMessage = ref('')
let catalogRequest: AbortController | null = null
const catalogProvider = computed<CloudModelProvider | null>(() => {
  const p = aiProvider.value
  return p === 'anthropic' || p === 'openai' || p === 'gemini' ? p : null
})
const models = computed(() => catalogModels.value ?? providerInfo.value?.models ?? [])
function euCapable(p: AiProvider): boolean { return aiCreds.value?.providers?.[p]?.eu_capable ?? false }
function providerConfigured(p: AiProvider): boolean { return aiCreds.value?.providers?.[p]?.configured ?? false }
function providerBadge(p: AiProvider) { return aiProviderBadge(p, aiCreds.value?.ai_provider, providerConfigured(p)) }
// EU-required → provider musí být EU-capable (fail-closed vizuálně; server ho stejně odmítne)
const providerBlockedByEu = computed(() => aiEuRequired.value && !euCapable(aiProvider.value))

function normalizeOpenAiUrl(url: string) {
  return url.trim().replace(/\/+$/, '') || 'https://api.openai.com'
}

const canLoadModelCatalog = computed(() => {
  if (!catalogProvider.value || providerBlockedByEu.value) return false
  if (credForm.api_key.trim()) return true
  if (!providerInfo.value?.configured) return false
  return catalogProvider.value !== 'openai'
    || normalizeOpenAiUrl(credForm.base_url) === normalizeOpenAiUrl(providerInfo.value.base_url ?? '')
})

const aiConfigured = computed(() => !!providerInfo.value?.configured)
const aiExtractCount = computed(() => providerInfo.value?.extractions_count ?? 0)

function syncCredForm() {
  clearModelCatalog()
  const inf = providerInfo.value
  credForm.api_key = ''
  credForm.clear_api_key = false
  credForm.default_model = inf?.uses_system_default_model ? '' : (inf?.default_model ?? models.value[0] ?? '')
  credForm.endpoint = inf?.endpoint ?? ''
  credForm.deployment = inf?.deployment ?? ''
  credForm.api_version = inf?.api_version ?? ''
  credForm.base_url = inf?.base_url ?? ''
  credForm.workspace_id = inf?.workspace_id ?? ''
  credTestMsg.value = null
}

function clearModelCatalog() {
  catalogRequest?.abort()
  catalogRequest = null
  catalogLoading.value = false
  catalogModels.value = null
  catalogMessage.value = ''
}

watch([() => credForm.api_key, () => credForm.base_url, () => credForm.workspace_id, providerBlockedByEu], clearModelCatalog, { flush: 'sync' })

function aiModelErrorMessage(code: string): string | undefined {
  switch (code) {
    case 'model_catalog_unavailable':
    case 'model_catalog_empty':
    case 'model_catalog_incomplete':
    case 'model_catalog_invalid_key':
    case 'model_catalog_endpoint_key_required':
    case 'model_invalid':
    case 'model_unavailable':
    case 'openai_base_url_invalid':
    case 'workspace_id_invalid':
    case 'residency_conflict':
      return t(`aiGateway.${code}`)
    case 'provider_not_configured':
      return t('aiGateway.err_key_required')
    case 'validation_failed':
      return t('aiGateway.invalid_settings')
    case 'forbidden':
      return t('errors.forbidden')
    default:
      return undefined
  }
}

async function loadModelCatalog() {
  const provider = catalogProvider.value
  if (!provider || !canLoadModelCatalog.value || catalogLoading.value) return
  const request = new AbortController()
  catalogRequest = request
  catalogLoading.value = true
  catalogMessage.value = ''
  const apiKey = credForm.api_key.trim()
  const payload: Pick<AiCredentialsPayload, 'api_key' | 'base_url' | 'workspace_id'> = {}
  if (apiKey) payload.api_key = apiKey
  if (provider === 'openai') payload.base_url = credForm.base_url.trim()
  if (provider === 'anthropic') payload.workspace_id = credForm.workspace_id.trim()
  try {
    const result = await integrationsApi.listCloudModels(provider, payload, request.signal)
    if (request.signal.aborted) return
    catalogModels.value = result.models.length ? result.models : null
    if (result.catalog_error) {
      catalogMessage.value = t(`aiGateway.${result.catalog_error}`)
    } else if (!result.models.length) {
      catalogMessage.value = t('aiGateway.model_catalog_empty')
    }
  } catch (e) {
    if (request.signal.aborted) return
    catalogModels.value = null
    catalogMessage.value = aiModelErrorMessage(apiErrorCode(e)) ?? t('aiGateway.model_catalog_unavailable')
  } finally {
    if (catalogRequest === request) {
      catalogRequest = null
      catalogLoading.value = false
    }
  }
}

// keepProvider: po uložení/smazání klíče zůstane vybraná záložka, kterou uživatel
// právě upravuje — jinak by skočila zpět na aktivního poskytovatele brány.
async function loadAiCreds(keepProvider = false) {
  const version = aiContextVersion
  const supplierId = suppliers.currentSupplierId
  try {
    const testMsg = credTestMsg.value
    const credentials = await integrationsApi.getAiCredentials()
    if (version !== aiContextVersion || supplierId !== suppliers.currentSupplierId) return
    aiCreds.value = credentials
    clientAiEnabled.value = credentials.client_ai_extraction_enabled === true
    clientAiMonthlyLimit.value = credentials.client_ai_extraction_usage?.limit ?? 100
    suppliers.patchSupplier(supplierId, {
      client_ai_extraction_enabled: clientAiEnabled.value,
      client_ai_extraction_available: clientAiEnabled.value && !!credentials.providers[credentials.ai_provider]?.configured,
    })
    if (!keepProvider) aiProvider.value = aiCreds.value.ai_provider
    aiRegion.value = aiCreds.value.ai_data_region
    aiEuRequired.value = aiCreds.value.ai_eu_residency_required
    aiNotes.value = aiCreds.value.ai_extraction_notes ?? ''
    aiEffort.value = aiCreds.value.ai_effort ?? 'default'
    aiTuningMsg.value = null
    syncCredForm()
    if (keepProvider) credTestMsg.value = testMsg
  } catch {
    // Backend brána ještě nemusí být nasazená — degradujeme defenzivně (UI zůstane prázdné).
    if (version === aiContextVersion) aiCreds.value = null
  }
}

async function saveAiTuning() {
  if (aiTuningSaving.value) return
  aiTuningSaving.value = true
  aiTuningMsg.value = null
  try {
    const r = await integrationsApi.setAiTuning({
      ai_extraction_notes: aiNotes.value,
      ai_effort: aiEffort.value,
    })
    if (aiCreds.value) {
      aiCreds.value.ai_extraction_notes = r.ai_extraction_notes
      aiCreds.value.ai_effort = r.ai_effort
    }
    aiNotes.value = r.ai_extraction_notes
    aiEffort.value = r.ai_effort
    aiTuningMsg.value = { ok: true, text: t('common.saved') }
  } catch (e: any) {
    aiTuningMsg.value = { ok: false, text: e?.response?.data?.message ?? t('common.save_failed') }
  } finally {
    aiTuningSaving.value = false
  }
}

async function loadAiAssist() {
  try {
    aiAssist.value = await settingsApi.getAiAssist()
    aiAssistEnabled.value = aiAssist.value.enabled
    aiAssistScopes.value = [...aiAssist.value.scope]
    aiAssistDpa.value = aiAssist.value.dpa_exempt || !!aiAssist.value.dpa_confirmed[aiAssist.value.provider]
  } catch {
    aiAssist.value = null
  }
}

async function saveAiAssist() {
  if (!aiAssist.value || aiAssistSaving.value) return
  aiAssistSaving.value = true
  const provider = aiAssist.value.provider
  const wasConfirmed = aiAssist.value.dpa_exempt || !!aiAssist.value.dpa_confirmed[provider]
  try {
    aiAssist.value = await settingsApi.updateAiAssist({
      enabled: aiAssistEnabled.value,
      scope: aiAssistScopes.value,
      ...(!wasConfirmed && aiAssistDpa.value ? { dpa_confirm: provider } : {}),
      ...(wasConfirmed && !aiAssistDpa.value ? { dpa_revoke: provider } : {}),
    })
    aiAssistEnabled.value = aiAssist.value.enabled
    aiAssistScopes.value = [...aiAssist.value.scope]
    aiAssistDpa.value = aiAssist.value.dpa_exempt || !!aiAssist.value.dpa_confirmed[aiAssist.value.provider]
    toast.success(t('common.saved'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    aiAssistSaving.value = false
  }
}

async function unmuteAiSource(source: 'knn' | 'llm') {
  try {
    aiAssist.value = await settingsApi.updateAiAssist({ unmute_source: source })
    toast.success(t('common.saved'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

function selectProvider(p: AiProvider) {
  if (aiProvider.value === p) return
  aiProvider.value = p
  syncCredForm()
}

async function saveClientAiExtraction() {
  if (clientAiSaving.value || !validClientAiLimit.value) return
  const version = aiContextVersion
  const supplierId = suppliers.currentSupplierId
  const enabled = clientAiEnabled.value
  clientAiSaving.value = true
  try {
    await settingsApi.updateSupplier({ client_ai_extraction_enabled: enabled, client_ai_extraction_monthly_limit: clientAiMonthlyLimit.value })
    if (version !== aiContextVersion || supplierId !== suppliers.currentSupplierId) return
    await loadAiCreds(true)
    if (version === aiContextVersion) toast.success(t('common.saved'))
  } catch (e) {
    if (version === aiContextVersion && supplierId === suppliers.currentSupplierId) toast.error(apiErrorMessage(e))
  } finally {
    if (version === aiContextVersion) clientAiSaving.value = false
  }
}

async function saveAiSelection() {
  aiSavingSelection.value = true
  try {
    await settingsApi.updateSupplier({
      ai_provider: aiProvider.value,
      ai_data_region: aiRegion.value,
      ai_eu_residency_required: aiEuRequired.value,
    })
    await loadAiCreds()
    await loadAiAssist()
    toast.success(t('aiGateway.selection_saved'))
    if (!providerConfigured(aiProvider.value)) toast.warning(t('aiGateway.warn_not_configured'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    aiSavingSelection.value = false
  }
}

function validateKeyClient(): string | null {
  const k = credForm.api_key
  if (!k) return null // prázdné = zachovat stávající
  if (aiProvider.value === 'anthropic' && !k.startsWith('sk-ant-')) return t('aiGateway.err_key_anthropic')
  if (aiProvider.value === 'openai' && !k.startsWith('sk-')) return t('aiGateway.err_key_openai')
  return null
}

async function saveAiCredentials() {
  const err = validateKeyClient()
  if (err) { toast.error(err); return }
  if (aiProvider.value !== 'ollama' && !credForm.api_key && !providerConfigured(aiProvider.value)) { toast.error(t('aiGateway.err_key_required')); return }
  credSaving.value = true
  credTestMsg.value = null
  bulkResult.value = null
  try {
    const applyToCompanies = !auth.crossSupplierCopyDisabled && bulkApply.value
    const switching = !!aiCreds.value && aiCreds.value.ai_provider !== aiProvider.value
    const selection = {
      ai_provider: aiProvider.value,
      ai_data_region: aiRegion.value,
      ai_eu_residency_required: aiEuRequired.value,
    }
    // Server kopiuje region a EU rezidenci z uloženého stavu této firmy, takže
    // při rozkopírování musí být volba brány uložená dřív než klíč.
    if (applyToCompanies) await settingsApi.updateSupplier(selection)
    const payload: AiCredentialsPayload = { provider: aiProvider.value }
    if (credForm.api_key) payload.api_key = credForm.api_key
    if (credForm.default_model || providerInfo.value?.system_default_model) payload.default_model = credForm.default_model
    if (aiProvider.value === 'azure_openai') {
      payload.endpoint = credForm.endpoint
      payload.deployment = credForm.deployment
      payload.api_version = credForm.api_version
    }
    if (aiProvider.value === 'openai' || aiProvider.value === 'ollama') payload.base_url = credForm.base_url
    if (aiProvider.value === 'anthropic') payload.workspace_id = credForm.workspace_id.trim()
    if (aiProvider.value === 'ollama' && credForm.clear_api_key) payload.clear_api_key = true
    if (applyToCompanies) {
      payload.apply_to_all_companies = true
      payload.only_unconfigured = bulkOnlyUnconfigured.value
    }
    const r = await integrationsApi.setAiCredentials(payload)
    if (r.tested === false || r.test_ok === null) {
      credTestMsg.value = { ok: true, text: t('common.saved') }
    } else {
      credTestMsg.value = r.test_ok
        ? { ok: true, text: t('aiGateway.test_ok', { model: r.model || '' }) }
        : { ok: false, text: r.test_error || t('aiGateway.test_failed') }
    }
    credForm.api_key = ''
    // Vybraný poskytovatel = aktivní poskytovatel: „Uložit" ukládá i volbu brány.
    // Jinak by uživatel uložil klíč a extrakce by dál běžela přes jiného poskytovatele
    // (typicky bez klíče). Výsledek testu se jen ohlásí, volbu nepodmiňuje.
    if (switching) {
      if (!applyToCompanies) await settingsApi.updateSupplier(selection)
      await loadAiAssist()
      toast.success(t('aiGateway.switched_active', { provider: providerLabel(aiProvider.value) }))
    }
    // dpa_exempt závisí na uložené adrese Ollamy (privátní → veřejná vrací DPA checkbox).
    else if (aiProvider.value === 'ollama') await loadAiAssist()
    if (r.bulk) reportBulk(r.bulk)
    await loadAiCreds(true)
  } catch (e) {
    const code = apiErrorCode(e)
    const localized = code === 'azure_endpoint_key_required'
      ? t('aiGateway.err_azure_endpoint_key_required')
      : catalogProvider.value ? aiModelErrorMessage(code) : undefined
    credTestMsg.value = { ok: false, text: localized ?? apiErrorMessage(e) }
  } finally {
    credSaving.value = false
  }
}

function bulkFailureMessage(result: AiBulkResult) {
  if (result.reason === 'key_required') return t('aiGateway.bulk_key_required')
  if (result.reason === 'forbidden') return t('aiGateway.bulk_forbidden')
  return t('aiGateway.bulk_not_applied')
}

function reportBulk(b: AiBulkResult) {
  bulkResult.value = b
  if (!b.applied) {
    toast.warning(bulkFailureMessage(b))
    return
  }
  const n = b.updated?.length ?? 0
  if (n > 0) toast.success(t('aiGateway.bulk_updated', { n }))
  else toast.info(t('aiGateway.bulk_none'))
}

async function testAiConnection() {
  credTesting.value = true
  credTestMsg.value = null
  try {
    const r = await integrationsApi.testAiConnection(aiProvider.value)
    credTestMsg.value = r.test_ok
      ? { ok: true, text: t('aiGateway.test_ok', { model: r.model || '' }) }
      : { ok: false, text: r.test_error || t('aiGateway.test_failed') }
  } catch (e) {
    credTestMsg.value = { ok: false, text: apiErrorMessage(e) }
  } finally {
    credTesting.value = false
  }
}

async function deleteAiCredentials() {
  if (!confirm(t('aiGateway.delete_confirm'))) return
  try {
    await integrationsApi.deleteAiCredentials(aiProvider.value)
    await loadAiCreds(true)
    toast.success(t('aiGateway.deleted'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

watch(() => suppliers.currentSupplierId, () => {
  aiContextVersion++
  aiCreds.value = null
  syncCredForm()
  clientAiEnabled.value = false
  clientAiMonthlyLimit.value = 100
  clientAiSaving.value = false
  void loadAiCreds()
})

function providerLabel(p: AiProvider): string { return t(`aiGateway.provider.${p}`) }

onMounted(() => {
  loadIdokladStatus()
  loadFakStatus()
  loadAiCreds()
  loadAiAssist()
})

</script>

<template>
  <div class="max-w-4xl">
    <div class="mb-4">
      <h1 class="text-2xl font-semibold">{{ t('integrations.title') }}</h1>
      <p class="text-sm text-neutral-500 mt-0.5">{{ t(activeTab === 'webhooks' ? 'integrations.webhooks.subtitle' : 'integrations.subtitle') }}</p>
    </div>

    <div class="border-b border-neutral-200 mb-4 flex gap-1 overflow-x-auto">
      <button
        v-for="tt in tabs" :key="tt"
        :aria-pressed="activeTab === tt"
        @click="selectTab(tt)"
        class="cursor-pointer px-4 py-2 text-sm border-b-2 transition whitespace-nowrap"
        :class="activeTab === tt
          ? 'border-primary-600 text-primary-700 font-medium'
          : 'border-transparent text-neutral-600 hover:text-neutral-900'"
      >
        {{ t('integrations.' + tt + '.tab') }}
      </button>
    </div>

    <WebhookSettings v-if="activeTab === 'webhooks' && suppliers.currentSupplierId"
      :key="[suppliers.currentSupplierId, webhookTemplateId].join(':')" :template-id="webhookTemplateId" :help-href="webhookHelpHref" />

    <!-- ════ iDoklad tab ════ -->
    <div v-else-if="activeTab === 'idoklad'" class="space-y-4">
      <!-- Box: credentials -->
      <div class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
        <h2 class="text-sm font-medium text-neutral-700 mb-2">{{ t('integrations.idoklad.credentials_title') }}</h2>
        <p class="text-xs text-neutral-500 mb-4">{{ t('integrations.idoklad.credentials_hint') }}</p>

        <div class="rounded-md bg-primary-50 border border-primary-200 px-3 py-2 text-sm text-primary-700 mb-4" v-if="idokladStatus?.configured">
          <strong>✓ {{ t('integrations.idoklad.configured') }}</strong>
          <span v-if="idokladStatus.client_id" class="ml-2 font-mono text-xs">{{ idokladStatus.client_id.slice(0, 12) }}…</span>
        </div>

        <div class="space-y-3">
          <div>
            <label class="block text-sm text-neutral-700 mb-1">{{ t('integrations.idoklad.client_id') }} *</label>
            <input v-model="idokladClientId" type="text" maxlength="256"
                   class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono"
                   placeholder="01234567-89ab-cdef-0123-456789abcdef" />
          </div>
          <div>
            <label class="block text-sm text-neutral-700 mb-1">{{ t('integrations.idoklad.client_secret') }} *</label>
            <div class="flex gap-2">
              <input v-model="idokladClientSecret" :type="showSecret ? 'text' : 'password'" maxlength="512"
                     class="flex-1 h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono"
                     :placeholder="idokladStatus?.configured ? t('integrations.idoklad.secret_placeholder_existing') : ''" />
              <button type="button" @click="showSecret = !showSecret"
                      class="cursor-pointer h-10 px-3 border border-neutral-300 rounded-md hover:bg-neutral-50 text-sm">
                {{ showSecret ? '🙈' : '👁' }}
              </button>
            </div>
            <p class="text-xs text-neutral-500 mt-1">{{ t('integrations.idoklad.secret_hint') }}</p>
          </div>
        </div>

        <div v-if="idokladTestMsg" class="mt-3 rounded-md px-3 py-2 text-sm"
             :class="idokladTestMsg.ok ? 'bg-success-50 text-success-600 border border-success-500/40' : 'bg-danger-50 text-danger-500 border border-danger-500/40'">
          {{ idokladTestMsg.text }}
        </div>

        <div class="flex items-center justify-between gap-2 mt-4 pt-4 border-t border-neutral-100">
          <button v-if="idokladStatus?.configured" type="button" @click="deleteIdokladCreds"
                  class="cursor-pointer h-10 px-4 text-sm border border-danger-500/50 text-danger-500 hover:bg-danger-50 rounded-md">
            {{ t('integrations.idoklad.delete') }}
          </button>
          <span v-else></span>
          <button type="button" @click="saveIdokladCreds" :disabled="idokladSaving"
                  class="cursor-pointer h-10 px-5 text-sm bg-primary-600 hover:bg-primary-700 disabled:bg-neutral-300 text-white font-medium rounded-md">
            {{ idokladSaving ? '…' : t('integrations.idoklad.save_and_test') }}
          </button>
        </div>

        <details class="mt-4 text-xs text-neutral-500">
          <summary class="cursor-pointer hover:text-neutral-700">{{ t('integrations.idoklad.how_to_get') }}</summary>
          <ol class="mt-2 list-decimal list-inside space-y-1">
            <li>{{ t('integrations.idoklad.step1') }}</li>
            <li>{{ t('integrations.idoklad.step2') }}</li>
            <li>{{ t('integrations.idoklad.step3') }}</li>
            <li>{{ t('integrations.idoklad.step4') }}</li>
          </ol>
        </details>
      </div>

      <!-- Box: import controls -->
      <div v-if="idokladStatus?.configured" class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
        <h2 class="text-sm font-medium text-neutral-700 mb-3">{{ t('integrations.idoklad.run_title') }}</h2>

        <div v-if="!isJobRunning" class="space-y-3">
          <p class="text-sm text-neutral-600">{{ t('integrations.idoklad.run_hint') }}</p>
          <p v-if="startParams.include_issued || startParams.include_proformas" class="text-sm text-neutral-600">{{ t('integrations.idoklad.issued_status_hint') }}</p>
          <p v-if="startParams.include_proformas" class="text-sm text-warning-700">{{ t('integrations.idoklad.proformas_hint') }}</p>
          <div class="grid grid-cols-2 gap-3">
            <label class="flex items-center gap-2 text-sm">
              <input v-model="startParams.include_bank_accounts" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              {{ t('integrations.idoklad.include_bank_accounts') }}
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="startParams.include_bank_transactions" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              <span :title="t('integrations.idoklad.include_bank_transactions_hint')">{{ t('integrations.idoklad.include_bank_transactions') }}</span>
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="startParams.include_clients" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              {{ t('integrations.idoklad.include_clients') }}
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="startParams.include_issued" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              {{ t('integrations.idoklad.include_issued') }}
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="startParams.include_proformas" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              <span :title="t('integrations.idoklad.issued_status_hint')">{{ t('integrations.idoklad.include_proformas') }}</span>
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="startParams.include_sales_receipts" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              <span :title="t('integrations.idoklad.issued_status_hint')">{{ t('integrations.idoklad.include_sales_receipts') }}</span>
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="startParams.include_quotes" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              <span :title="t('integrations.idoklad.include_quotes_hint')">{{ t('integrations.idoklad.include_quotes') }}</span>
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="startParams.include_received" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              {{ t('integrations.idoklad.include_received') }}
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="startParams.include_receipts" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              {{ t('integrations.idoklad.include_receipts') }}
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="startParams.incremental" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              <span :title="t('integrations.idoklad.incremental_hint')">{{ t('integrations.idoklad.incremental') }}</span>
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="startParams.download_attachments" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              <span :title="t('integrations.idoklad.download_attachments_hint')">{{ t('integrations.idoklad.download_attachments') }}</span>
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="startParams.dry_run" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              {{ t('integrations.idoklad.dry_run') }}
            </label>
          </div>
          <button type="button" @click="startImport" :disabled="starting"
                  class="cursor-pointer w-full h-10 bg-primary-600 hover:bg-primary-700 disabled:bg-neutral-300 text-white text-sm font-medium rounded-md inline-flex items-center justify-center gap-2">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M14.752 11.168l-3.197-2.132A1 1 0 0 0 10 9.87v4.263a1 1 0 0 0 1.555.832l3.197-2.132a1 1 0 0 0 0-1.664z"/><path stroke-linecap="round" stroke-linejoin="round" d="M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z"/></svg>
            {{ starting ? '…' : t('integrations.idoklad.start_import') }}
          </button>
        </div>

        <div v-if="currentJob" class="space-y-3">
          <div class="flex items-center justify-between text-sm">
            <div>
              <span class="font-medium">Job #{{ currentJob.id }}</span>
              <span class="ml-2 px-2 py-0.5 text-xs rounded border"
                    :class="{
                      'bg-neutral-100 text-neutral-600 border-neutral-200': currentJob.status === 'queued',
                      'bg-primary-50 text-primary-700 border-primary-500/40': currentJob.status === 'running',
                      'bg-success-50 text-success-600 border-success-500/40': currentJob.status === 'completed',
                      'bg-warning-50 text-warning-600 border-warning-500/40 font-medium': currentJob.status === 'completed_with_warnings',
                      'bg-danger-50 text-danger-500 border-danger-500/40': currentJob.status === 'failed',
                      'bg-warning-50 text-warning-600 border-warning-500/40': currentJob.status === 'cancelled',
                    }">
                {{ t('integrations.idoklad.status.' + currentJob.status) }}
              </span>
            </div>
            <div class="flex gap-2">
              <button v-if="isJobRunning" type="button" @click="cancelImport"
                      :disabled="currentJob.cancel_requested"
                      class="cursor-pointer h-8 px-3 text-xs border border-danger-500/50 text-danger-500 hover:bg-danger-50 disabled:opacity-50 rounded-md">
                {{ currentJob.cancel_requested ? t('integrations.idoklad.cancelling') : t('integrations.idoklad.cancel') }}
              </button>
              <button type="button" @click="deleteImport"
                      class="cursor-pointer h-8 px-3 text-xs border border-neutral-300 text-neutral-600 hover:bg-neutral-100 rounded-md">
                {{ t('integrations.idoklad.delete') }}
              </button>
            </div>
          </div>

          <div v-if="currentJob.current_step" class="text-sm text-neutral-600">{{ currentJob.current_step }}</div>

          <div v-if="progressPercent !== null" class="space-y-1">
            <div class="w-full h-2 bg-neutral-100 rounded-full overflow-hidden">
              <div class="h-full bg-primary-500 transition-all" :style="{ width: progressPercent + '%' }"></div>
            </div>
            <div class="text-xs text-neutral-500 font-mono">
              {{ currentJob.processed }} / {{ currentJob.total_items }} ({{ progressPercent }}%)
            </div>
          </div>

          <div class="grid grid-cols-3 gap-2 text-sm">
            <div class="bg-success-50 border border-success-500/40 rounded p-2">
              <div class="text-xs text-success-600">{{ t('integrations.idoklad.created') }}</div>
              <div class="font-mono font-semibold text-success-600">{{ currentJob.created_count }}</div>
            </div>
            <div class="bg-warning-50 border border-warning-500/40 rounded p-2">
              <div class="text-xs text-warning-600">{{ t('integrations.idoklad.skipped') }}</div>
              <div class="font-mono font-semibold text-warning-600">{{ currentJob.skipped_count }}</div>
            </div>
            <div class="bg-danger-50 border border-danger-500/40 rounded p-2">
              <div class="text-xs text-danger-500">{{ t('integrations.idoklad.failed') }}</div>
              <div class="font-mono font-semibold text-danger-500">{{ currentJob.failed_count }}</div>
            </div>
          </div>

          <div v-if="currentJob.last_error" class="rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 text-sm text-danger-500">
            {{ currentJob.last_error }}
          </div>
          <ImportJobReport v-if="currentJob.report" :report="currentJob.report" />

          <details v-if="currentJob.log_text" class="text-xs">
            <summary class="cursor-pointer text-neutral-600 hover:text-neutral-900">{{ t('integrations.idoklad.log') }}</summary>
            <pre class="mt-2 max-h-72 overflow-y-auto bg-neutral-900 text-neutral-100 p-3 rounded font-mono text-[11px] whitespace-pre-wrap">{{ currentJob.log_text }}</pre>
          </details>
        </div>
      </div>
    </div>

    <!-- ════ Fakturoid tab ════ -->
    <div v-else-if="activeTab === 'fakturoid'" class="space-y-4">
      <div class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
        <h2 class="text-sm font-medium text-neutral-700 mb-2">{{ t('integrations.fakturoid.credentials_title') }}</h2>
        <p class="text-xs text-neutral-500 mb-4">{{ t('integrations.fakturoid.credentials_hint') }}</p>

        <div class="rounded-md bg-primary-50 border border-primary-200 px-3 py-2 text-sm text-primary-700 mb-4" v-if="fakStatus?.configured">
          <strong>✓ {{ t('integrations.idoklad.configured') }}</strong>
          <span v-if="fakStatus.slug" class="ml-2 font-mono text-xs">{{ fakStatus.slug }}</span>
          <span v-if="fakStatus.auth_mode === 'oauth2'" class="ml-2 text-xs">· OAuth2</span>
          <span v-else-if="fakStatus.auth_mode === 'basic'" class="ml-2 text-xs">· BasicAuth ({{ fakStatus.email }})</span>
        </div>

        <!-- OAuth2 vs BasicAuth auth mode picker -->
        <div class="rounded-md bg-neutral-50 border border-neutral-200 p-3 mb-4">
          <div class="flex gap-2 mb-2">
            <button type="button" @click="fakAuthMode = 'oauth2'"
                    class="cursor-pointer px-3 py-1.5 text-xs rounded-md border transition"
                    :class="fakAuthMode === 'oauth2'
                      ? 'bg-primary-600 text-white border-primary-600 font-medium'
                      : 'bg-surface text-neutral-700 border-neutral-300 hover:border-neutral-400'">
              {{ t('integrations.fakturoid.mode_oauth') }}
            </button>
            <button type="button" @click="fakAuthMode = 'basic'"
                    class="cursor-pointer px-3 py-1.5 text-xs rounded-md border transition"
                    :class="fakAuthMode === 'basic'
                      ? 'bg-primary-600 text-white border-primary-600 font-medium'
                      : 'bg-surface text-neutral-700 border-neutral-300 hover:border-neutral-400'">
              {{ t('integrations.fakturoid.mode_basic') }}
            </button>
          </div>
          <p class="text-xs text-neutral-600 leading-relaxed">
            {{ fakAuthMode === 'oauth2'
              ? t('integrations.fakturoid.mode_oauth_hint')
              : t('integrations.fakturoid.mode_basic_hint') }}
          </p>
        </div>

        <div class="space-y-3">
          <div>
            <label class="block text-sm text-neutral-700 mb-1">{{ t('integrations.fakturoid.slug') }} *</label>
            <input v-model="fakSlug" type="text" maxlength="64"
                   class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono"
                   placeholder="moje-firma" />
            <p class="text-xs text-neutral-500 mt-1">{{ t('integrations.fakturoid.slug_hint') }}</p>
          </div>

          <!-- OAuth2 block -->
          <template v-if="fakAuthMode === 'oauth2'">
            <div>
              <label class="block text-sm text-neutral-700 mb-1">{{ t('integrations.fakturoid.client_id') }} *</label>
              <input v-model="fakClientId" type="text" maxlength="190"
                     class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono"
                     placeholder="abcd1234efgh5678..." />
              <p class="text-xs text-neutral-500 mt-1">{{ t('integrations.fakturoid.client_id_hint') }}</p>
            </div>
            <div>
              <label class="block text-sm text-neutral-700 mb-1">{{ t('integrations.fakturoid.client_secret') }} *</label>
              <div class="flex gap-2">
                <input v-model="fakClientSecret" :type="fakShowSecret ? 'text' : 'password'" maxlength="512"
                       class="flex-1 h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono"
                       :placeholder="fakStatus?.has_oauth ? t('integrations.fakturoid.secret_placeholder_existing') : ''" />
                <button type="button" @click="fakShowSecret = !fakShowSecret"
                        class="cursor-pointer h-10 px-3 border border-neutral-300 rounded-md hover:bg-neutral-50 text-sm">
                  {{ fakShowSecret ? '🙈' : '👁' }}
                </button>
              </div>
              <p class="text-xs text-neutral-500 mt-1">{{ t('integrations.fakturoid.client_secret_hint') }}</p>
            </div>
          </template>

          <!-- Legacy BasicAuth block -->
          <template v-else>
            <div>
              <label class="block text-sm text-neutral-700 mb-1">{{ t('integrations.fakturoid.email') }} *</label>
              <input v-model="fakEmail" type="email" maxlength="255"
                     class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm"
                     placeholder="me@example.com" />
            </div>
            <div>
              <label class="block text-sm text-neutral-700 mb-1">{{ t('integrations.fakturoid.api_key') }} *</label>
              <div class="flex gap-2">
                <input v-model="fakApiKey" :type="fakShowKey ? 'text' : 'password'" maxlength="512"
                       class="flex-1 h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono"
                       :placeholder="fakStatus?.has_basic ? t('integrations.fakturoid.key_placeholder_existing') : ''" />
                <button type="button" @click="fakShowKey = !fakShowKey"
                        class="cursor-pointer h-10 px-3 border border-neutral-300 rounded-md hover:bg-neutral-50 text-sm">
                  {{ fakShowKey ? '🙈' : '👁' }}
                </button>
              </div>
              <p class="text-xs text-neutral-500 mt-1">{{ t('integrations.fakturoid.key_hint') }}</p>
            </div>
          </template>
        </div>

        <div v-if="fakTestMsg" class="mt-3 rounded-md px-3 py-2 text-sm"
             :class="fakTestMsg.ok ? 'bg-success-50 text-success-600 border border-success-500/40' : 'bg-danger-50 text-danger-500 border border-danger-500/40'">
          {{ fakTestMsg.text }}
        </div>

        <div class="flex items-center justify-between gap-2 mt-4 pt-4 border-t border-neutral-100">
          <button v-if="fakStatus?.configured" type="button" @click="deleteFakCreds"
                  class="cursor-pointer h-10 px-4 text-sm border border-danger-500/50 text-danger-500 hover:bg-danger-50 rounded-md">
            {{ t('integrations.idoklad.delete') }}
          </button>
          <span v-else></span>
          <button type="button" @click="saveFakCreds" :disabled="fakSaving"
                  class="cursor-pointer h-10 px-5 text-sm bg-primary-600 hover:bg-primary-700 disabled:bg-neutral-300 text-white font-medium rounded-md">
            {{ fakSaving ? '…' : t('integrations.idoklad.save_and_test') }}
          </button>
        </div>
      </div>

      <!-- Box: import controls -->
      <div v-if="fakStatus?.configured" class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
        <h2 class="text-sm font-medium text-neutral-700 mb-3">{{ t('integrations.idoklad.run_title') }}</h2>

        <div v-if="!isJobRunning" class="space-y-3">
          <div class="grid grid-cols-2 gap-3">
            <label class="flex items-center gap-2 text-sm">
              <input v-model="fakStartParams.include_clients" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              {{ t('integrations.fakturoid.include_subjects') }}
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="fakStartParams.include_issued" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              {{ t('integrations.idoklad.include_issued') }}
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="fakStartParams.include_received" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              {{ t('integrations.fakturoid.include_expenses') }}
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="fakStartParams.incremental" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              <span :title="t('integrations.idoklad.incremental_hint')">{{ t('integrations.idoklad.incremental') }}</span>
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="fakStartParams.download_attachments" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              <span :title="t('integrations.idoklad.download_attachments_hint')">{{ t('integrations.idoklad.download_attachments') }}</span>
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="fakStartParams.dry_run" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              <span :title="t('integrations.fakturoid.dry_run_hint')">{{ t('integrations.idoklad.dry_run') }}</span>
            </label>
          </div>
          <button type="button" @click="startFakImport" :disabled="fakStarting"
                  class="cursor-pointer w-full h-10 bg-primary-600 hover:bg-primary-700 disabled:bg-neutral-300 text-white text-sm font-medium rounded-md inline-flex items-center justify-center gap-2">
            {{ fakStarting ? '…' : t('integrations.idoklad.start_import') }}
          </button>
        </div>

        <div v-if="currentJob" class="space-y-3">
          <div class="flex items-center justify-between text-sm">
            <div>
              <span class="font-medium">Job #{{ currentJob.id }}</span>
              <span class="ml-2 px-2 py-0.5 text-xs rounded border"
                    :class="{
                      'bg-neutral-100 text-neutral-600 border-neutral-200': currentJob.status === 'queued',
                      'bg-primary-50 text-primary-700 border-primary-500/40': currentJob.status === 'running',
                      'bg-success-50 text-success-600 border-success-500/40': currentJob.status === 'completed',
                      'bg-warning-50 text-warning-600 border-warning-500/40 font-medium': currentJob.status === 'completed_with_warnings',
                      'bg-danger-50 text-danger-500 border-danger-500/40': currentJob.status === 'failed',
                      'bg-warning-50 text-warning-600 border-warning-500/40': currentJob.status === 'cancelled',
                    }">
                {{ t('integrations.idoklad.status.' + currentJob.status) }}
              </span>
            </div>
            <div class="flex gap-2">
              <button v-if="isJobRunning" type="button" @click="cancelImport"
                      :disabled="currentJob.cancel_requested"
                      class="cursor-pointer h-8 px-3 text-xs border border-danger-500/50 text-danger-500 hover:bg-danger-50 disabled:opacity-50 rounded-md">
                {{ currentJob.cancel_requested ? t('integrations.idoklad.cancelling') : t('integrations.idoklad.cancel') }}
              </button>
              <button type="button" @click="deleteImport"
                      class="cursor-pointer h-8 px-3 text-xs border border-neutral-300 text-neutral-600 hover:bg-neutral-100 rounded-md">
                {{ t('integrations.idoklad.delete') }}
              </button>
            </div>
          </div>
          <div v-if="currentJob.current_step" class="text-sm text-neutral-600">{{ currentJob.current_step }}</div>
          <div class="grid grid-cols-3 gap-2 text-sm">
            <div class="bg-success-50 border border-success-500/40 rounded p-2">
              <div class="text-xs text-success-600">{{ t('integrations.idoklad.created') }}</div>
              <div class="font-mono font-semibold text-success-600">{{ currentJob.created_count }}</div>
            </div>
            <div class="bg-warning-50 border border-warning-500/40 rounded p-2">
              <div class="text-xs text-warning-600">{{ t('integrations.idoklad.skipped') }}</div>
              <div class="font-mono font-semibold text-warning-600">{{ currentJob.skipped_count }}</div>
            </div>
            <div class="bg-danger-50 border border-danger-500/40 rounded p-2">
              <div class="text-xs text-danger-500">{{ t('integrations.idoklad.failed') }}</div>
              <div class="font-mono font-semibold text-danger-500">{{ currentJob.failed_count }}</div>
            </div>
          </div>
          <div v-if="currentJob.last_error" class="rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 text-sm text-danger-500">
            {{ currentJob.last_error }}
          </div>
          <ImportJobReport v-if="currentJob.report" :report="currentJob.report" />
          <details v-if="currentJob.log_text" class="text-xs">
            <summary class="cursor-pointer text-neutral-600 hover:text-neutral-900">{{ t('integrations.idoklad.log') }}</summary>
            <pre class="mt-2 max-h-72 overflow-y-auto bg-neutral-900 text-neutral-100 p-3 rounded font-mono text-[11px] whitespace-pre-wrap">{{ currentJob.log_text }}</pre>
          </details>
        </div>
      </div>
    </div>

    <!-- ════ AI extrakční brána (Epic F7 — 4 provideři + EU rezidence) ════ -->
    <div v-else-if="activeTab === 'ai'" class="flex flex-col gap-4">
      <!-- Konfigurace brány: onboarding rozbalené když aktivní provider není nakonfig. -->
      <details :open="!aiConfigured"
               :class="['group space-y-4', aiConfigured ? 'order-2' : 'order-1']">
        <summary class="cursor-pointer select-none list-none [&::-webkit-details-marker]:hidden inline-flex items-center gap-2 px-3 py-2 rounded-md border border-neutral-200 bg-neutral-50 text-sm font-medium text-neutral-700 hover:bg-neutral-100">
          <svg class="w-4 h-4 text-neutral-400 transition-transform group-open:rotate-90" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
          </svg>
          <span>{{ t('aiGateway.settings_title') }}</span>
          <span v-if="aiConfigured" class="ml-1 font-mono text-xs font-normal text-success-600">✓ {{ providerLabel(aiProvider) }}</span>
          <span v-if="aiEuRequired" class="ml-1 px-1.5 py-0.5 rounded text-[10px] font-semibold bg-success-50 text-success-600 border border-success-500/40 inline-flex items-center gap-1">
            <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ t('aiGateway.eu_badge') }}
          </span>
        </summary>

        <!-- Privacy notice -->
        <div class="rounded-md bg-warning-50 border border-warning-500/40 px-4 py-3 text-sm text-warning-700">
          <div class="flex gap-2 items-start">
            <svg class="w-5 h-5 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01M4.93 19h14.14c1.54 0 2.5-1.67 1.73-3L13.73 4a2 2 0 0 0-3.46 0L3.2 16c-.77 1.33.19 3 1.73 3z"/>
            </svg>
            <div class="space-y-1">
              <strong>{{ t('integrations.ai.privacy_title') }}</strong>
              <p class="text-xs leading-relaxed">{{ t('aiGateway.privacy_body') }}</p>
            </div>
          </div>
        </div>

        <div v-if="aiCreds" class="bg-surface border border-neutral-200 rounded-lg p-4 space-y-3">
          <label class="flex items-center gap-2 text-sm font-medium text-neutral-700">
            <input v-model="clientAiEnabled" type="checkbox" data-test="client-ai-extraction" :disabled="clientAiSaving" />
            {{ t('aiGateway.client_extraction_enabled') }}
          </label>
          <p class="text-xs text-neutral-500">{{ t('aiGateway.client_extraction_hint') }}</p>
          <label class="block text-sm text-neutral-700">
            {{ t('aiGateway.client_extraction_monthly_limit') }}
            <input v-model.number="clientAiMonthlyLimit" type="number" min="0" max="100000" step="1" data-test="client-ai-monthly-limit" :disabled="clientAiSaving"
                   class="mt-1 block h-9 w-40 rounded-md border border-neutral-300 bg-surface px-2" />
          </label>
          <p class="text-xs text-neutral-500">{{ t('aiGateway.client_extraction_limit_hint') }}</p>
          <p v-if="aiCreds.client_ai_extraction_usage" data-test="client-ai-usage" class="text-sm text-neutral-700">
            {{ t('aiGateway.client_extraction_usage', aiCreds.client_ai_extraction_usage) }}
          </p>
          <p class="text-xs text-neutral-500">{{ t('aiGateway.client_extraction_usage_hint') }}</p>
          <div class="flex flex-wrap gap-2">
            <button type="button" data-test="save-client-ai-extraction" :class="btnFilled('primary')"
                    :disabled="clientAiSaving || !validClientAiLimit || (clientAiEnabled === !!aiCreds.client_ai_extraction_enabled && clientAiMonthlyLimit === (aiCreds.client_ai_extraction_usage?.limit ?? 100))" @click="saveClientAiExtraction">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path :d="ICONS.check" /></svg>
              {{ clientAiSaving ? t('common.saving') : t('common.save') }}
            </button>
          </div>
        </div>

        <!-- Výběr providera + EU rezidence -->
        <div class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm space-y-4">
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-2">{{ t('aiGateway.provider_label') }}</label>
            <div class="flex flex-wrap gap-2">
              <button v-for="p in ALL_PROVIDERS" :key="p" type="button"
                :disabled="aiEuRequired && !euCapable(p)"
                @click="selectProvider(p)"
                :class="['cursor-pointer px-3 py-1.5 text-sm rounded-md border transition inline-flex items-center gap-1.5 disabled:opacity-40 disabled:cursor-not-allowed',
                  aiProvider === p ? 'bg-primary-600 text-white border-primary-600 font-medium' : 'bg-surface text-neutral-700 border-neutral-300 hover:border-neutral-400']">
                {{ providerLabel(p) }}
                <span v-if="providerConfigured(p)" class="text-success-500" :class="aiProvider === p ? 'text-white' : ''">✓</span>
                <span v-if="providerBadge(p) === 'active'" data-test="badge-active"
                  class="ml-0.5 px-1.5 py-px rounded text-[10px] font-semibold uppercase tracking-wide"
                  :class="aiProvider === p ? 'bg-white/20 text-white' : 'bg-success-50 text-success-700'">
                  {{ t('aiGateway.active_badge') }}
                </span>
                <span v-else-if="providerBadge(p) === 'no_key'" data-test="badge-no-key"
                  :title="t('aiGateway.no_key_badge_title')"
                  class="ml-0.5 px-1.5 py-px rounded text-[10px] font-semibold uppercase tracking-wide"
                  :class="aiProvider === p ? 'bg-danger-500 text-white' : 'bg-danger-50 text-danger-600'">
                  {{ t('aiGateway.no_key_badge') }}
                </span>
                <span v-if="p === RECOMMENDED_PROVIDER"
                  class="ml-0.5 px-1.5 py-px rounded text-[10px] font-semibold uppercase tracking-wide"
                  :class="aiProvider === p ? 'bg-white/20 text-white' : 'bg-primary-50 text-primary-700'">
                  {{ t('aiGateway.recommended_badge') }}
                </span>
              </button>
            </div>
            <p v-if="aiCreds && aiCreds.ai_provider !== aiProvider" class="mt-2 text-xs text-warning-700">
              {{ t(providerConfigured(aiCreds.ai_provider) ? 'aiGateway.not_active_hint' : 'aiGateway.not_active_hint_no_key',
                   { active: providerLabel(aiCreds.ai_provider), provider: providerLabel(aiProvider) }) }}
            </p>
          </div>

          <div class="flex flex-wrap items-center gap-4">
            <label class="inline-flex items-center gap-2 text-sm cursor-pointer">
              <input type="checkbox" v-model="aiEuRequired" class="rounded border-neutral-300 text-primary-600" />
              {{ t('aiGateway.eu_required') }}
            </label>
            <span v-if="aiEuRequired" class="px-2 py-0.5 rounded text-xs font-semibold bg-success-50 text-success-600 border border-success-500/40 inline-flex items-center gap-1">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
              {{ t('aiGateway.eu_badge') }}
            </span>
            <div class="flex items-center gap-2">
              <label class="text-sm text-neutral-600">{{ t('aiGateway.region_label') }}</label>
              <select v-model="aiRegion" class="h-9 px-2 border border-neutral-300 rounded-md bg-surface text-sm">
                <option value="eu">{{ t('aiGateway.region_eu') }}</option>
                <option value="us" :disabled="aiEuRequired">{{ t('aiGateway.region_us') }}</option>
              </select>
            </div>
          </div>

          <p v-if="providerBlockedByEu" class="text-xs text-danger-500 inline-flex items-center gap-1">
            <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.bell" /></svg>
            {{ t('aiGateway.residency_conflict') }}
          </p>

          <div class="flex justify-end pt-2 border-t border-neutral-100">
            <button type="button" :class="btnFilled('primary')" :disabled="aiSavingSelection" @click="saveAiSelection">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
              {{ aiSavingSelection ? t('common.saving') : t('aiGateway.save_selection') }}
            </button>
          </div>
        </div>

        <!-- Per-provider credentials (klíč write-only) -->
        <div class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
          <h2 class="text-sm font-medium text-neutral-700 mb-1">{{ t('aiGateway.credentials_title', { provider: providerLabel(aiProvider) }) }}</h2>
          <p class="text-xs text-neutral-500 mb-1">{{ t('aiGateway.credentials_hint') }}</p>

          <div v-if="!providerConfigured(aiProvider)" data-test="ai-onboarding"
               class="my-4 rounded-md border border-primary-200 bg-primary-50 px-4 py-3 text-sm text-neutral-700 space-y-3">
            <div>
              <strong class="text-primary-700">{{ t('aiGateway.onboarding_title') }}</strong>
              <p class="mt-1 text-xs leading-relaxed">{{ t('aiGateway.onboarding_intro') }}</p>
            </div>
            <ol v-if="aiProvider === 'ollama'" class="list-decimal pl-5 space-y-1 text-xs leading-relaxed">
              <li>{{ t('aiGateway.ollama_onboarding_step1') }}</li>
              <li>{{ t('aiGateway.ollama_onboarding_step2') }}</li>
              <li>{{ t('aiGateway.ollama_onboarding_step3') }}</li>
            </ol>
            <ol v-else class="list-decimal pl-5 space-y-1 text-xs leading-relaxed">
              <li>{{ t('aiGateway.onboarding_step1', { provider: providerLabel(aiProvider) }) }}</li>
              <li>{{ t('aiGateway.onboarding_step2') }}</li>
              <li>{{ t('aiGateway.onboarding_step3') }}</li>
              <li>{{ t('aiGateway.onboarding_step4') }}</li>
            </ol>
            <a :href="PROVIDER_KEY_URLS[aiProvider]" target="_blank" rel="noopener noreferrer"
               :class="[btnFilled('primary'), 'whitespace-nowrap']">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
              {{ aiProvider === 'ollama' ? t('aiGateway.ollama_download_button') : t('aiGateway.get_key_button', { provider: providerLabel(aiProvider) }) }}
            </a>
          </div>
          <p v-else class="text-xs text-neutral-500 mb-4">
            {{ t('aiGateway.key_link') }}
            <a :href="PROVIDER_KEY_URLS[aiProvider]" target="_blank" rel="noopener noreferrer"
               class="font-medium text-primary-700 underline break-all">{{ PROVIDER_KEY_URLS[aiProvider] }}</a>
          </p>

          <div v-if="providerConfigured(aiProvider)" class="rounded-md bg-primary-50 border border-primary-200 px-3 py-2 text-sm text-primary-700 mb-4">
            <strong>✓ {{ t('integrations.idoklad.configured') }}</strong>
            <span v-if="providerInfo?.default_model" class="ml-2 font-mono text-xs">{{ providerInfo?.default_model }}</span>
            <span class="ml-3 text-xs">{{ t('aiGateway.extractions_count', { n: aiExtractCount }) }}</span>
            <span v-if="providerInfo?.residency_label" class="ml-3 text-xs">· {{ providerInfo?.residency_label }}</span>
          </div>

          <p v-if="providerInfo?.replaced_model" role="status"
             class="rounded-md bg-warning-50 border border-warning-500/40 px-3 py-2 text-sm text-warning-600 mb-4">
            {{ t('aiGateway.model_replaced', { previous: providerInfo.replaced_model, current: providerInfo.default_model }) }}
          </p>

          <div class="space-y-3">
            <!-- API key (write-only) — anthropic/openai/gemini -->
            <div v-if="aiProvider !== 'azure_openai' && aiProvider !== 'ollama'">
              <label class="block text-sm text-neutral-700 mb-1">{{ t('aiGateway.api_key') }} *</label>
              <div class="flex gap-2">
                <input v-model="credForm.api_key" :type="credShowKey ? 'text' : 'password'" maxlength="512"
                       class="flex-1 h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono"
                       :placeholder="providerConfigured(aiProvider) ? t('aiGateway.key_placeholder_existing') : (aiProvider === 'anthropic' ? 'sk-ant-…' : aiProvider === 'openai' ? 'sk-…' : 'AIza…')" />
                <button type="button" @click="credShowKey = !credShowKey"
                        class="cursor-pointer h-10 px-3 border border-neutral-300 rounded-md hover:bg-neutral-50 text-sm">
                  {{ credShowKey ? '🙈' : '👁' }}
                </button>
              </div>
            </div>

            <!-- Azure OpenAI: endpoint + deployment + api-version + key -->
            <template v-if="aiProvider === 'azure_openai'">
              <div>
                <label class="block text-sm text-neutral-700 mb-1">{{ t('aiGateway.azure_endpoint') }} *</label>
                <input v-model="credForm.endpoint" type="text" maxlength="255"
                       class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono"
                       placeholder="https://my-res.openai.azure.com" />
              </div>
              <div class="grid grid-cols-2 gap-3">
                <div>
                  <label class="block text-sm text-neutral-700 mb-1">{{ t('aiGateway.azure_deployment') }} *</label>
                  <input v-model="credForm.deployment" type="text" maxlength="128"
                         class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono" placeholder="gpt-4o" />
                </div>
                <div>
                  <label class="block text-sm text-neutral-700 mb-1">{{ t('aiGateway.azure_api_version') }}</label>
                  <input v-model="credForm.api_version" type="text" maxlength="32"
                         class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono" placeholder="2024-10-21" />
                </div>
              </div>
              <div>
                <label class="block text-sm text-neutral-700 mb-1">{{ t('aiGateway.api_key') }} *</label>
                <div class="flex gap-2">
                  <input v-model="credForm.api_key" :type="credShowKey ? 'text' : 'password'" maxlength="512"
                         class="flex-1 h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono"
                         :placeholder="providerConfigured(aiProvider) ? t('aiGateway.key_placeholder_existing') : ''" />
                  <button type="button" @click="credShowKey = !credShowKey"
                          class="cursor-pointer h-10 px-3 border border-neutral-300 rounded-md hover:bg-neutral-50 text-sm">
                    {{ credShowKey ? '🙈' : '👁' }}
                  </button>
                </div>
              </div>
            </template>

            <!-- Anthropic: volitelné ID workspace pro klíč bez přiřazeného workspace -->
            <div v-if="aiProvider === 'anthropic'">
              <label class="block text-sm text-neutral-700 mb-1">{{ t('aiGateway.anthropic_workspace_id') }}</label>
              <input v-model="credForm.workspace_id" type="text" maxlength="128"
                     class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono"
                     placeholder="wrkspc_…" />
              <p class="text-xs text-neutral-500 mt-1">{{ t('aiGateway.anthropic_workspace_id_hint') }}</p>
            </div>

            <!-- OpenAI: volitelný EU base_url -->
            <div v-if="aiProvider === 'openai'">
              <label class="block text-sm text-neutral-700 mb-1">{{ t('aiGateway.openai_base_url') }}</label>
              <input v-model="credForm.base_url" type="text" maxlength="255"
                     class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono"
                     placeholder="https://eu.api.openai.com" />
              <p class="text-xs text-neutral-500 mt-1">{{ t('aiGateway.openai_base_url_hint') }}</p>
            </div>

            <!-- Ollama: adresa + model ze seznamu nainstalovaných + volitelný klíč -->
            <OllamaProviderFields v-if="aiProvider === 'ollama'" :key="'ollama-' + (providerInfo?.base_url ?? '')"
                                  v-model:base-url="credForm.base_url" v-model:model="credForm.default_model"
                                  v-model:api-key="credForm.api_key" v-model:clear-api-key="credForm.clear_api_key"
                                  :has-api-key="!!providerInfo?.has_api_key" />

            <div v-if="aiProvider !== 'ollama' && models.length">
              <label for="ai-extraction-default-model" class="block text-sm text-neutral-700 mb-1">{{ t('aiGateway.model') }}</label>
              <div class="flex flex-wrap items-center gap-2">
                <select id="ai-extraction-default-model" v-model="credForm.default_model" class="min-w-0 flex-1 h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
                  <option v-if="providerInfo?.system_default_model" value="">
                    {{ t('aiGateway.model_system_default', { model: providerInfo.system_default_model }) }}
                  </option>
                  <option v-if="catalogProvider && credForm.default_model && !models.includes(credForm.default_model)" :value="credForm.default_model" disabled>
                    {{ t('aiGateway.model_not_listed', { model: credForm.default_model }) }}
                  </option>
                  <option v-for="m in models" :key="m" :value="m">{{ m }}</option>
                </select>
                <button v-if="canLoadModelCatalog" type="button" :class="[btnOutline('neutral'), 'whitespace-nowrap']"
                        :disabled="catalogLoading || credSaving" @click="loadModelCatalog">
                  <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.search" /></svg>
                  {{ t(catalogLoading ? 'aiGateway.model_catalog_loading' : 'aiGateway.model_catalog_load') }}
                </button>
              </div>
              <p v-if="catalogMessage" role="status" class="text-xs text-warning-600 mt-1">{{ catalogMessage }}</p>
              <p v-if="aiProvider === 'anthropic' && /^claude-opus-5-6(?:-\d{8})?$/.test(credForm.default_model)"
                 role="status" class="text-xs text-warning-600 mt-1">
                {{ t('aiGateway.opus_56_retention') }}
              </p>
            </div>
          </div>

          <div v-if="credTestMsg" class="mt-3 rounded-md px-3 py-2 text-sm"
               :class="credTestMsg.ok ? 'bg-success-50 text-success-600 border border-success-500/40' : 'bg-danger-50 text-danger-500 border border-danger-500/40'">
            {{ credTestMsg.text }}
          </div>

          <!-- Ladění extrakce — platí pro tenanta napříč providery, ne jen pro vybraného. -->
          <div v-if="aiCreds" class="mt-4 pt-4 border-t border-neutral-100 space-y-4">
            <div>
              <label class="block text-sm text-neutral-700 mb-1">{{ t('aiGateway.effort') }}</label>
              <select v-model="aiEffort" class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
                <option v-for="e in aiEffortOptions" :key="e" :value="e">{{ t(`aiGateway.effort_${e}`) }}</option>
              </select>
              <p class="mt-1 text-xs text-neutral-500">{{ t('aiGateway.effort_hint') }}</p>
            </div>

            <div>
              <label class="block text-sm text-neutral-700 mb-1">{{ t('aiGateway.notes') }}</label>
              <textarea v-model="aiNotes" rows="4" :maxlength="aiNotesMax"
                        :placeholder="t('aiGateway.notes_placeholder')"
                        class="w-full px-3 py-2 border border-neutral-300 rounded-md bg-surface text-sm"></textarea>
              <div class="mt-1 flex items-start justify-between gap-3">
                <p class="text-xs text-neutral-500">{{ t('aiGateway.notes_hint') }}</p>
                <span class="text-xs text-neutral-400 shrink-0">{{ aiNotes.length }} / {{ aiNotesMax }}</span>
              </div>
            </div>

            <div v-if="aiTuningMsg" class="rounded-md px-3 py-2 text-sm"
                 :class="aiTuningMsg.ok ? 'bg-success-50 text-success-600 border border-success-500/40' : 'bg-danger-50 text-danger-500 border border-danger-500/40'">
              {{ aiTuningMsg.text }}
            </div>

            <div class="flex justify-end">
              <button type="button" :class="btnOutline('primary')" :disabled="aiTuningSaving || !aiTuningDirty" @click="saveAiTuning">
                {{ aiTuningSaving ? t('common.loading') : t('aiGateway.save_tuning') }}
              </button>
            </div>
          </div>

          <!-- Rozkopírování klíče do dalších firem (cílové firmy určuje server) -->
          <div v-if="!auth.crossSupplierCopyDisabled" class="mt-4 pt-4 border-t border-neutral-100 space-y-2">
            <label class="flex items-start gap-2 text-sm text-neutral-700 cursor-pointer">
              <input v-model="bulkApply" type="checkbox" data-test="bulk-apply" class="mt-0.5 rounded border-neutral-300 text-primary-600" />
              <span>{{ t('aiGateway.bulk_apply') }}</span>
            </label>
            <div v-if="bulkApply" class="ml-6 space-y-1">
              <label class="flex items-start gap-2 text-sm text-neutral-700 cursor-pointer">
                <input v-model="bulkOnlyUnconfigured" type="checkbox" data-test="bulk-only-unconfigured" class="mt-0.5 rounded border-neutral-300 text-primary-600" />
                <span>{{ t('aiGateway.bulk_only_unconfigured') }}</span>
              </label>
              <p class="text-xs text-neutral-500">{{ t('aiGateway.bulk_hint') }}</p>
            </div>
          </div>

          <div v-if="bulkResult" data-test="bulk-result" class="mt-3 rounded-md border border-neutral-200 bg-neutral-50 px-3 py-2 text-sm text-neutral-700 space-y-1">
            <strong class="block">{{ t('aiGateway.bulk_result_title') }}</strong>
            <p v-if="!bulkResult.applied" class="text-warning-700">{{ bulkFailureMessage(bulkResult) }}</p>
            <template v-else>
              <p v-if="bulkResult.updated?.length" class="text-success-600">
                {{ t('aiGateway.bulk_updated', { n: bulkResult.updated.length }) }}: {{ bulkResult.updated.map(c => c.name).join(', ') }}
              </p>
              <p v-if="bulkResult.skipped_configured?.length">
                {{ t('aiGateway.bulk_skipped_configured', { n: bulkResult.skipped_configured.length }) }}: {{ bulkResult.skipped_configured.map(c => c.name).join(', ') }}
              </p>
              <p v-if="bulkResult.skipped_constraint?.length" class="text-warning-700">
                {{ t('aiGateway.bulk_skipped_constraint', { n: bulkResult.skipped_constraint.length }) }}: {{ bulkResult.skipped_constraint.map(c => c.name).join(', ') }}
              </p>
              <p v-if="bulkResult.skipped_forbidden?.length" class="text-warning-700">
                {{ t('aiGateway.bulk_skipped_forbidden', { n: bulkResult.skipped_forbidden.length }) }}: {{ bulkResult.skipped_forbidden.map(c => c.name).join(', ') }}
              </p>
              <p v-if="!bulkResult.updated?.length && !bulkResult.skipped_configured?.length && !bulkResult.skipped_constraint?.length && !bulkResult.skipped_forbidden?.length">
                {{ t('aiGateway.bulk_none') }}
              </p>
            </template>
          </div>

          <div class="flex items-center justify-between gap-2 mt-4 pt-4 border-t border-neutral-100">
            <button v-if="providerConfigured(aiProvider)" type="button" :class="btnOutline('danger')" @click="deleteAiCredentials">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
              {{ t('common.delete') }}
            </button>
            <span v-else></span>
            <div class="flex items-center gap-2">
              <button v-if="providerConfigured(aiProvider)" type="button" :class="btnOutline('neutral')" :disabled="credTesting" @click="testAiConnection">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.play" /></svg>
                {{ credTesting ? t('common.loading') : t('aiGateway.test_connection') }}
              </button>
              <button type="button" :class="btnFilled('primary')" :disabled="credSaving" data-test="save-ai-credentials" @click="saveAiCredentials">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                {{ t(credSaving ? 'common.saving' : credForm.api_key.trim() && !credForm.clear_api_key ? 'integrations.idoklad.save_and_test' : 'common.save') }}
              </button>
            </div>
          </div>
        </div>
      </details>

      <!-- Samotný AI import je vytažený do Nákup → AI import (§12b) — tady jen odkaz -->
      <div v-if="aiConfigured" class="order-1 rounded-md bg-primary-50 border border-primary-200 px-4 py-3 text-sm text-primary-700">
        {{ t('integrations.ai.import_moved') }}
        <RouterLink to="/purchase-invoices/ai-import" class="ml-1 font-medium underline hover:no-underline">
          {{ t('integrations.ai.open_import') }}
        </RouterLink>
      </div>

      <section v-if="aiAssist" class="order-3 rounded-lg border border-neutral-200 bg-surface p-5 shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 class="text-base font-semibold text-neutral-800">{{ t('automation.ai.settings_title') }}</h2>
            <p class="mt-1 text-xs text-neutral-500">{{ t('automation.ai.never_posts') }}</p>
          </div>
          <label class="inline-flex cursor-pointer items-center gap-2 text-sm font-medium text-neutral-700 whitespace-nowrap">
            <input v-model="aiAssistEnabled" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
            {{ t('automation.ai.enable') }}
          </label>
        </div>

        <div class="mt-4 flex flex-wrap gap-4">
          <label class="inline-flex cursor-pointer items-center gap-2 text-sm">
            <input v-model="aiAssistScopes" type="checkbox" value="bank_tx" class="rounded border-neutral-300 text-primary-600" />
            {{ t('automation.ai.scope_bank') }}
          </label>
          <label class="inline-flex cursor-pointer items-center gap-2 text-sm">
            <input v-model="aiAssistScopes" type="checkbox" value="purchase_invoices" class="rounded border-neutral-300 text-primary-600" />
            {{ t('automation.ai.scope_purchases') }}
          </label>
        </div>

        <div class="mt-4 rounded-md border border-primary-200 bg-primary-50 p-4 text-sm text-primary-800">
          <strong>{{ t('automation.ai.sent_data_title') }}</strong>
          <p class="mt-1 text-xs leading-relaxed">{{ t('automation.ai.sent_data_body') }}</p>
          <p class="mt-1 text-xs leading-relaxed">{{ t('automation.ai.never_sent_body') }}</p>
          <a href="/manual?ch=53_Automat#53119-ai-navrhy-uctovani" target="_blank" rel="noopener" class="mt-2 inline-block text-xs font-medium text-primary-700 underline">{{ t('automation.ai.manual_link') }}</a>
        </div>

        <p v-if="aiAssist.dpa_exempt" class="mt-4 text-xs text-neutral-600">{{ t('automation.ai.dpa_exempt_local') }}</p>
        <label v-else class="mt-4 flex cursor-pointer items-start gap-2 text-sm text-neutral-700">
          <input v-model="aiAssistDpa" type="checkbox" class="mt-0.5 rounded border-neutral-300 text-primary-600" />
          <span>{{ t('automation.ai.dpa_confirm', { provider: aiAssist.provider_label }) }}</span>
        </label>
        <p v-if="aiAssistEnabled && !aiAssistDpa" class="mt-1 text-xs text-danger-500">{{ t('automation.ai.dpa_required') }}</p>

        <div class="mt-4 grid gap-3 rounded-md bg-neutral-50 p-3 text-xs text-neutral-600 sm:grid-cols-3">
          <span>{{ t('automation.ai.knn_progress', { n: aiAssist.knn_warm.labels.bank_transaction, min: 20 }) }} · {{ t('automation.ai.scope_bank') }}</span>
          <span>{{ t('automation.ai.knn_progress', { n: aiAssist.knn_warm.labels.purchase_invoice, min: 20 }) }} · {{ t('automation.ai.scope_purchases') }}</span>
          <span>{{ t('automation.ai.usage_today', { used: aiAssist.today_used, limit: aiAssist.daily_limit }) }}</span>
        </div>

        <div v-if="aiAssist.muted_sources.length" class="mt-4 space-y-2">
          <div v-for="mute in aiAssist.muted_sources" :key="mute.source" class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-warning-200 bg-warning-50 p-3 text-sm text-warning-700">
            <span>{{ t('automation.ai.muted', { source: mute.source }) }}</span>
            <button type="button" :class="btnOutline('neutral')" @click="unmuteAiSource(mute.source)">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.play" /></svg>
              {{ t('automation.ai.unmute') }}
            </button>
          </div>
        </div>

        <div class="mt-4 flex flex-wrap justify-end gap-2 border-t border-neutral-100 pt-4">
          <button type="button" :class="btnFilled('primary')" :disabled="aiAssistSaving || (aiAssistEnabled && (!aiAssistDpa || aiAssistScopes.length === 0))" @click="saveAiAssist">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ aiAssistSaving ? t('common.saving') : t('common.save') }}
          </button>
        </div>
      </section>
    </div>

    <!-- Fallback (žádný tab nevyhovuje) -->
    <div v-else class="bg-surface border border-neutral-200 rounded-lg p-8 shadow-sm text-center text-neutral-500 text-sm">
      —
    </div>
  </div>
</template>
