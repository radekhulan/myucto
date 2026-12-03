<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { apiErrorCode } from '@/api/errors'
import { kbPlusApiPlans, kbPlusCredentialFields, kbPlusOnboardingApi, type KbPlusApiPlan, type KbPlusCredentials, type KbPlusOnboardingStatus, type KbPlusStartRequest } from '@/api/kbPlusOnboarding'
import { useDemoMode } from '@/composables/useDemoMode'
import { formatDateTime } from '@/composables/useFormat'
import { kbPlusErrorKey, navigateToKbPlus } from '@/utils/kbPlusOnboarding'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'

const props = defineProps<{ currencyId: number; canWrite: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const route = useRoute()
const { blockDemoMutation } = useDemoMode()
const state = ref<KbPlusOnboardingStatus | null>(null)
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const submitted = ref(false)
const reenter = ref(false)
const paymentBatches = ref(false)
const plan = ref<KbPlusApiPlan>('plus')
const planSaved = ref(false)
const fileInput = ref<HTMLInputElement | null>(null)
const certificateName = ref('')
const certificateReading = ref(false)
const fields = ref<KbPlusCredentials>(emptyFields())
const apiKeyFields = kbPlusCredentialFields.filter(field => field.endsWith('_api_key'))
let requestVersion = 0
let certificateVersion = 0
const required = computed(() => (reenter.value ? state.value?.registration_fields : state.value?.required_fields) ?? [])
const optional = computed(() => state.value?.optional_fields ?? ['certificate_password'])
const needsCertificate = computed(() => required.value.includes('certificate_p12'))
// Přes aplikaci MyÚčta firma klíče ani certifikát nezadává, jen zvolí dávky a pokračuje do KB.
const viaApp = computed(() => state.value?.platform === true)
const appRegistration = computed(() => viaApp.value && (state.value?.status === 'not_registered' || reenter.value))
const pending = computed(() => ['registration_pending', 'authorization_pending'].includes(state.value?.status ?? ''))
const connected = computed(() => state.value?.status === 'connected' && !!state.value.api_plan)
const knownRequirements = computed(() => required.value.every(field => kbPlusCredentialFields.includes(field)))
const showForm = computed(() => props.canWrite && state.value?.server_ready === true && state.value.blockers.length === 0
  && knownRequirements.value && !submitted.value)
const canStart = computed(() => props.canWrite && !loading.value && !busy.value && !submitted.value && !certificateReading.value
  && state.value?.server_ready === true && state.value.blockers.length === 0 && knownRequirements.value
  && required.value.every(field => optional.value.includes(field) || !!fields.value[field]?.trim()))
const callbackResult = computed(() => String(route.query.currency_id ?? '') === String(props.currencyId)
  && ['connected', 'error'].includes(String(route.query.kb_plus ?? '')) ? String(route.query.kb_plus) : '')
const callbackError = computed(() => callbackResult.value === 'error' ? t(kbPlusErrorKey(String(route.query.code ?? ''))) : '')
const statusKey = computed(() => {
  const status = state.value?.status ?? 'not_registered'
  return `kb_plus.status_${['not_registered', 'registered', 'registration_pending', 'authorization_pending', 'connected', 'expired'].includes(status) ? status : 'not_registered'}`
})
const batchUnavailableKey = computed(() => {
  const reason = state.value?.capabilities.payment_batch_status
  if (reason === 'plan_basic') return 'kb_plus.batch_unavailable_plan_basic'
  if (reason === 'registration_scope_missing') return 'kb_plus.batch_unavailable_registration'
  if (reason === 'authorization_scope_missing') return 'kb_plus.batch_unavailable_authorization'
  return 'kb_plus.batch_unavailable'
})
const statementsUnavailableKey = computed(() => {
  const reason = state.value?.capabilities.statement_import_status
  if (reason === 'registration_scope_missing') return 'kb_plus.statements_unavailable_registration'
  if (reason === 'authorization_scope_missing') return 'kb_plus.statements_unavailable_authorization'
  return ''
})
const planLabelId = computed(() => `kb-plus-plan-${props.currencyId}`)

function emptyFields(): KbPlusCredentials {
  return { client_registration_api_key: '', oauth_api_key: '', adaa_api_key: '', batchda_api_key: '', certificate_p12: '', certificate_password: '' }
}
function clearCredentials() {
  certificateVersion++
  fields.value = emptyFields()
  certificateName.value = ''
  certificateReading.value = false
  if (fileInput.value) fileInput.value.value = ''
}
function startReentry() {
  reenter.value = true
  paymentBatches.value = plan.value !== 'basic' && state.value?.capabilities.payment_batch_status === 'registration_scope_missing'
}
function applyStatus(value: KbPlusOnboardingStatus) {
  state.value = value
  if (value.api_plan && kbPlusApiPlans.includes(value.api_plan)) plan.value = value.api_plan
}
async function load(notify = false) {
  const version = ++requestVersion
  loading.value = true
  error.value = ''
  try {
    const value = await kbPlusOnboardingApi.status(props.currencyId)
    if (version !== requestVersion) return
    if (value.provider !== 'kb_plus' || typeof value.server_ready !== 'boolean'
      || !['not_registered', 'registered', 'registration_pending', 'authorization_pending', 'connected', 'expired'].includes(value.status)
      || !Array.isArray(value.required_fields) || !value.required_fields.every(field => typeof field === 'string')
      || !Array.isArray(value.blockers) || !value.blockers.every(code => typeof code === 'string')) throw new Error()
    applyStatus(value)
    if (notify) emit('changed')
  } catch (e) {
    if (version === requestVersion) error.value = t(kbPlusErrorKey(apiErrorCode(e)))
  } finally {
    if (version === requestVersion) loading.value = false
  }
}
async function changePlan(value: KbPlusApiPlan) {
  if (!props.canWrite || busy.value || value === plan.value) return
  planSaved.value = false
  if (!connected.value) {
    plan.value = value
    if (value === 'basic') paymentBatches.value = false
    return
  }
  if (blockDemoMutation()) return
  const previous = plan.value
  const version = ++requestVersion
  plan.value = value
  busy.value = true
  error.value = ''
  try {
    applyStatus(await kbPlusOnboardingApi.plan(props.currencyId, value))
    if (version !== requestVersion) return
    planSaved.value = true
    emit('changed')
  } catch (e) {
    if (version !== requestVersion) return
    plan.value = previous
    error.value = t(kbPlusErrorKey(apiErrorCode(e)))
  } finally {
    if (version === requestVersion) busy.value = false
  }
}
async function readCertificate(event: Event) {
  const version = ++certificateVersion
  fields.value.certificate_p12 = ''
  certificateName.value = ''
  certificateReading.value = false
  error.value = ''
  const file = (event.target as HTMLInputElement).files?.[0]
  if (!file) return
  if (file.size === 0 || file.size > 24576) {
    error.value = t('kb_plus.error_certificate')
    return
  }
  certificateReading.value = true
  try {
    const bytes = await file.arrayBuffer()
    if (version !== certificateVersion) return
    fields.value.certificate_p12 = btoa(String.fromCharCode(...new Uint8Array(bytes)))
    certificateName.value = file.name
  } catch {
    if (version === certificateVersion) error.value = t('kb_plus.error_certificate')
  } finally {
    if (version === certificateVersion) certificateReading.value = false
  }
}
async function start() {
  if (!canStart.value || blockDemoMutation()) return
  if ((pending.value || state.value?.status === 'connected') && !window.confirm(t('kb_plus.restart_confirm'))) return
  busy.value = true
  error.value = ''
  const version = requestVersion
  const credentials: KbPlusStartRequest = {}
  for (const field of required.value) credentials[field] = field === 'certificate_password' ? fields.value[field] : fields.value[field].trim()
  if (required.value.length || appRegistration.value) credentials.payment_batches = plan.value !== 'basic' && paymentBatches.value
  if (viaApp.value && reenter.value) credentials.register = true
  credentials.api_plan = plan.value
  try {
    const result = await kbPlusOnboardingApi.start(props.currencyId, credentials)
    if (version !== requestVersion || !props.canWrite) return
    clearCredentials()
    submitted.value = true
    if (!navigateToKbPlus(result.redirect_url)) error.value = t('kb_plus.error_redirect')
  } catch (e) {
    if (version === requestVersion) error.value = t(kbPlusErrorKey(apiErrorCode(e)))
  } finally {
    if (version === requestVersion) {
      clearCredentials()
      busy.value = false
    }
  }
}
watch(() => props.currencyId, () => {
  clearCredentials()
  state.value = null
  busy.value = false
  submitted.value = false
  reenter.value = false
  paymentBatches.value = false
  plan.value = 'plus'
  planSaved.value = false
  void load()
}, { immediate: true })
watch(() => props.canWrite, value => { if (!value) clearCredentials() })
onBeforeUnmount(() => { requestVersion++; clearCredentials() })
</script>

<template>
  <section class="space-y-3" :aria-label="t('kb_plus.title')">
    <div class="rounded-md border border-neutral-200 bg-neutral-50 p-3 text-sm space-y-2">
      <p class="font-medium">{{ t('kb_plus.prerequisites_title') }}</p>
      <!-- Přes aplikaci MyÚčta jen to, co musí zařídit klient u banky; technika a server jsou naše věc. -->
      <p v-if="!viaApp">{{ t('kb_plus.intro') }}</p>
      <p>{{ t('kb_plus.prerequisite_bank') }}</p>
      <p v-if="!viaApp">{{ t('kb_plus.prerequisite_plan') }}</p>
      <p>{{ t('kb_plus.prerequisite_activation') }}</p>
      <div class="flex flex-wrap gap-3">
        <a href="https://www.kb.cz/cs/kbapi/extra-sluzba-api-business" target="_blank" rel="noopener noreferrer" class="underline">{{ t('kb_plus.official_service') }}</a>
        <a href="https://www.kb.cz/cs/kbapi/caste-dotazy-rozcestnik/caste-dotazy-extra-sluzba-api-business" target="_blank" rel="noopener noreferrer" class="underline">{{ t('kb_plus.official_faq') }}</a>
      </div>
      <p v-if="viaApp">{{ t('kb_plus.app_registration') }}</p>
      <template v-else>
        <p>{{ t('kb_plus.prerequisite_subscriptions') }}</p>
        <p>{{ t('kb_plus.prerequisite_certificate') }}</p>
        <p class="text-xs text-neutral-600">{{ t('kb_plus.prerequisite_server') }}</p>
      </template>
      <p class="text-xs text-neutral-600">{{ t('kb_plus.authorization_hint') }}</p>
    </div>
    <p v-if="!viaApp" role="note" class="rounded-md border border-warning-500/40 bg-warning-50 px-3 py-2 text-sm text-warning-700">{{ t('kb_plus.logging_warning') }}</p>
    <p v-if="loading" class="text-sm text-neutral-500" role="status">{{ t('common.loading') }}</p>
    <div v-if="state" class="space-y-2">
      <p class="text-sm font-medium" :class="state.status === 'connected' ? 'text-success-600' : 'text-neutral-700'" role="status">{{ t(statusKey) }}</p>
      <p v-if="state.expires_at && pending" class="text-xs text-neutral-500">{{ t('kb_plus.expires', { date: formatDateTime(state.expires_at) }) }}</p>
      <p v-if="callbackResult === 'connected' && state.status === 'connected'" class="text-sm text-success-600">{{ t('kb_plus.connected') }}</p>
      <p v-if="callbackError" class="text-sm text-danger-600" role="alert">{{ callbackError }}</p>
      <div class="space-y-2" data-testid="kb-plus-plan">
        <p :id="planLabelId" class="text-sm font-medium">{{ t('kb_plus.plan_title') }}</p>
        <p class="text-xs text-neutral-600">{{ t('kb_plus.plan_intro') }}</p>
        <div role="radiogroup" :aria-labelledby="planLabelId" class="grid sm:grid-cols-2 gap-2">
          <button
            v-for="option in kbPlusApiPlans"
            :key="option"
            type="button"
            role="radio"
            :aria-checked="plan === option"
            :data-plan="option"
            class="text-left p-3 border rounded-md transition disabled:cursor-not-allowed disabled:opacity-60"
            :class="plan === option ? 'border-primary-500 bg-primary-50 ring-2 ring-primary-500/20' : 'border-neutral-200 hover:border-neutral-300 hover:bg-neutral-50'"
            :disabled="!canWrite || busy || loading"
            @click="changePlan(option)"
          >
            <span class="block text-sm font-medium">{{ t(`kb_plus.plan_${option}`) }}</span>
            <span class="block text-xs text-neutral-600 mt-1">{{ t(`kb_plus.plan_${option}_hint`) }}</span>
          </button>
        </div>
        <p v-if="planSaved" class="text-sm text-success-600" role="status">{{ t('kb_plus.plan_saved') }}</p>
      </div>
      <div v-if="!state.server_ready || state.blockers.length" class="rounded-md border border-warning-500/40 bg-warning-50 p-3 text-sm space-y-1" role="alert">
        <p class="font-medium">{{ t('kb_plus.server_not_ready') }}</p>
        <p v-for="(blocker, index) in state.blockers" :key="index">{{ t(kbPlusErrorKey(blocker)) }}</p>
      </div>
      <p v-if="!knownRequirements" class="text-sm text-danger-600" role="alert">{{ t('kb_plus.error_generic') }}</p>
      <p v-if="pending" class="text-sm text-warning-700">{{ t('kb_plus.pending_hint') }}</p>
      <p v-if="statementsUnavailableKey" class="rounded-md border border-warning-500/40 bg-warning-50 px-3 py-2 text-sm text-warning-700" role="alert">{{ t(statementsUnavailableKey, { service: state.api_plan === 'basic' ? 'STATDA' : 'ADAA' }) }}</p>
      <p v-if="state.status !== 'not_registered' && !state.capabilities.payment_batch_submission" class="text-sm text-neutral-600">{{ t(batchUnavailableKey) }}</p>
      <form v-if="showForm" class="space-y-3" @submit.prevent="start">
        <div v-if="required.length" class="grid sm:grid-cols-2 gap-3">
          <label v-for="field in apiKeyFields.filter(value => required.includes(value))" :key="field" class="text-sm">
            {{ t(`kb_plus.field_${field}`) }}
            <input v-model="fields[field]" :name="field" type="password" autocomplete="new-password" spellcheck="false" autocapitalize="none" maxlength="4096" class="w-full h-9 px-3 mt-1 border border-neutral-300 rounded-md bg-surface" :disabled="busy" />
          </label>
          <div v-if="needsCertificate" class="text-sm min-w-0">
            <p>{{ t('kb_plus.field_certificate_p12') }}</p>
            <input ref="fileInput" type="file" accept=".p12,.pfx" class="hidden" tabindex="-1" :aria-label="t('kb_plus.field_certificate_p12')" :disabled="busy" @change="readCertificate" />
            <div class="flex flex-wrap items-center gap-2 mt-1">
              <button type="button" :class="btnOutline('neutral')" :disabled="busy" @click="fileInput?.click()">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path :d="ICONS.upload" /></svg>
                {{ t('kb_plus.choose_certificate') }}
              </button>
              <span class="text-neutral-600 break-all">{{ certificateName || t('kb_plus.no_certificate') }}</span>
            </div>
          </div>
          <label v-if="required.includes('certificate_password')" class="text-sm">{{ t('kb_plus.field_certificate_password') }}
            <input v-model="fields.certificate_password" name="certificate_password" type="password" autocomplete="new-password" maxlength="1024" class="w-full h-9 px-3 mt-1 border border-neutral-300 rounded-md bg-surface" :disabled="busy" />
          </label>
          <label v-if="plan !== 'basic'" class="text-sm sm:col-span-2 flex items-start gap-2">
            <input v-model="paymentBatches" name="payment_batches" type="checkbox" class="mt-0.5" :disabled="busy" />
            <span>
              <span class="font-medium">{{ t('kb_plus.payment_batches') }}</span>
              <span class="block text-xs text-neutral-500">{{ t('kb_plus.payment_batches_hint') }}</span>
            </span>
          </label>
          <p class="text-xs text-neutral-500 sm:col-span-2">{{ t('kb_plus.credentials_hint') }}</p>
        </div>
        <div v-else-if="appRegistration" class="space-y-2">
          <p class="text-sm text-neutral-600">{{ t('kb_plus.app_registration_hint') }}</p>
          <label v-if="plan !== 'basic'" class="text-sm flex items-start gap-2">
            <input v-model="paymentBatches" name="payment_batches" type="checkbox" class="mt-0.5" :disabled="busy" />
            <span>
              <span class="font-medium">{{ t('kb_plus.payment_batches') }}</span>
              <span class="block text-xs text-neutral-500">{{ t('kb_plus.payment_batches_hint') }}</span>
            </span>
          </label>
        </div>
        <p v-else class="text-sm text-neutral-600">{{ t(viaApp ? 'kb_plus.existing_app_client_hint' : 'kb_plus.existing_client_hint') }}</p>
        <div class="flex flex-wrap gap-2">
          <button v-if="!required.length && (state.registration_fields?.length || (viaApp && !appRegistration))" type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" :disabled="busy" @click="startReentry">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path :d="ICONS.edit" /></svg>
            {{ t(viaApp ? 'kb_plus.reregister_app' : 'kb_plus.reenter_keys') }}
          </button>
          <button type="submit" :class="btnFilled('primary')" class="whitespace-nowrap" :disabled="!canStart">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path :d="ICONS.link" /></svg>
            {{ busy ? t('common.loading') : t(pending || state.status === 'connected' ? 'kb_plus.restart' : 'kb_plus.start') }}
          </button>
          <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" :disabled="busy || loading" @click="load(true)">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path :d="ICONS.cycle" /></svg>
            {{ t('kb_plus.refresh') }}
          </button>
        </div>
      </form>
    </div>
    <p v-if="submitted && !error" class="text-sm text-neutral-600" role="status">{{ t('kb_plus.redirecting') }}</p>
    <p v-if="error" class="text-sm text-danger-600" role="alert">{{ error }}</p>
    <div v-if="!showForm" class="flex flex-wrap gap-2">
      <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" :disabled="busy || loading" @click="load(true)">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path :d="ICONS.cycle" /></svg>
        {{ t('kb_plus.refresh') }}
      </button>
    </div>
  </section>
</template>
