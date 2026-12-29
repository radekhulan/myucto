<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { authApi } from '@/api/auth'
import { api } from '@/api/client'
import { getCredential, isWebAuthnAvailable, webAuthnErrorKey } from '@/security/webauthn'
import { mobileAppCallback, type MobileAppTarget } from '@/security/oidc'

type Method = 'passkey' | 'totp' | 'password'

interface CompanyChoice {
  email: string
  companies: { id: number; name: string }[]
}

interface Verification {
  authorization: string
  methods: Method[]
  operation: string
}

type AuthorizationResult = Verification | { redirect_url: string }

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const mobilePrefix = '/api/auth/mobile/authorize?'
const mobile = ref(false)
const busy = ref(false)
const error = ref('')
const companies = ref<CompanyChoice>()
const verification = ref<Verification>()
const companyId = ref<number>()
const password = ref('')
const code = ref('')
const deepLink = ref('')
const appError = ref(false)
const passkeyAvailable = isWebAuthnAvailable()
let params: Record<string, string> = {}

function appTarget(): MobileAppTarget {
  return { redirect_uri: params.redirect_uri ?? '', state: params.state ?? '' }
}

function returnToApp(location: string, failed: boolean) {
  appError.value = failed
  deepLink.value = location
  window.location.assign(location)
}

// Chyby, se kterými uživatel v prohlížeči nic neudělá, vrací server i s adresou
// návratu do aplikace. Kdyby prohlížeč navigaci zablokoval, zůstane tlačítko.
function showError(reason: unknown) {
  const failure = (reason as { response?: { data?: { error?: { message?: unknown; redirect_url?: unknown } } } } | null)
    ?.response?.data?.error
  const callback = mobileAppCallback(failure?.redirect_url, appTarget())
  if (callback !== null) {
    error.value = typeof failure?.message === 'string' && failure.message !== '' ? failure.message : t('mobile_authorize.failed')
    returnToApp(callback, true)
    return
  }
  const key = webAuthnErrorKey(reason)
  error.value = key ? t(key) : t('mobile_authorize.failed')
}

onMounted(async () => {
  const target = route.query.target
  if (typeof target !== 'string' || target.length > 4096) {
    void router.replace('/profile/mcp-server')
    return
  }
  if (target.startsWith('/oauth/authorize?')) {
    window.location.replace(target)
    return
  }
  if (!target.startsWith(mobilePrefix)) {
    void router.replace('/profile/mcp-server')
    return
  }

  mobile.value = true
  busy.value = true
  const query = new URLSearchParams(target.slice(mobilePrefix.length))
  params = {
    provider: query.get('provider') ?? '',
    state: query.get('state') ?? '',
    code_challenge: query.get('code_challenge') ?? '',
    redirect_uri: query.get('redirect_uri') ?? '',
  }
  try {
    const { data } = await api.get<CompanyChoice>('/auth/mobile/authorize', { params, suppressLoginRedirect: true })
    companies.value = data
    companyId.value = data.companies[0]?.id
  } catch (reason) {
    showError(reason)
  } finally {
    busy.value = false
  }
})

function openApp(location: string) {
  const callback = mobileAppCallback(location, appTarget())
  if (callback === null || !new URL(callback).searchParams.has('code')) {
    throw new Error('Invalid mobile callback')
  }
  returnToApp(callback, false)
}

async function selectCompany() {
  if (busy.value || !companies.value?.companies.some(company => company.id === companyId.value)) return
  busy.value = true
  error.value = ''
  try {
    const { data } = await api.post<AuthorizationResult>('/auth/mobile/authorize', {
      ...params,
      supplier_id: companyId.value,
    }, { suppressLoginRedirect: true })
    if ('redirect_url' in data) openApp(data.redirect_url)
    else verification.value = data
  } catch (reason) {
    showError(reason)
  } finally {
    busy.value = false
  }
}

async function confirm(method: Method) {
  const current = verification.value
  if (busy.value || !current?.methods.includes(method)) return
  busy.value = true
  error.value = ''
  try {
    const proof: { step_up_token?: string; totp_code?: string; password?: string } = {}
    if (method === 'passkey') {
      const flow = await authApi.passkeyStepUpOptions(current.operation)
      const credential = await getCredential(flow.public_key)
      proof.step_up_token = await authApi.passkeyStepUpVerify(flow.flow_token, current.operation, credential)
    } else if (method === 'totp') {
      proof.totp_code = code.value.trim()
    } else {
      proof.password = password.value
    }
    const { data } = await api.post<{ redirect_url: string }>('/auth/mobile/authorize', {
      authorization: current.authorization,
      ...proof,
    }, { suppressLoginRedirect: true })
    openApp(data.redirect_url)
  } catch (reason) {
    verification.value = undefined
    showError(reason)
  } finally {
    password.value = ''
    code.value = ''
    busy.value = false
  }
}
</script>

<template>
  <main v-if="mobile" class="mx-auto max-w-md space-y-5 px-5 py-10">
    <h1 class="text-2xl font-semibold">{{ t('mobile_authorize.title') }}</h1>
    <p v-if="error" role="alert" class="text-danger-700">{{ error }}</p>
    <p v-if="busy && !companies" role="status">{{ t('mobile_authorize.loading') }}</p>
    <a v-if="deepLink" :href="deepLink" class="inline-block rounded bg-primary-600 px-4 py-2 text-white">
      {{ t(appError ? 'mobile_authorize.back_to_app' : 'mobile_authorize.open_app') }}
    </a>
    <template v-else-if="companies">
      <p>{{ companies.email }}</p>
      <p>{{ t('mobile_authorize.company_access') }}</p>
      <label class="block space-y-2">
        <span>{{ t('mobile_authorize.company') }}</span>
        <select v-model="companyId" :disabled="busy || !!verification" class="block w-full rounded border border-current px-3 py-2">
          <option v-for="company in companies.companies" :key="company.id" :value="company.id">{{ company.name }}</option>
        </select>
      </label>
      <button v-if="!verification" type="button" :disabled="busy || !companyId"
        class="rounded bg-primary-600 px-4 py-2 text-white" @click="selectCompany">
        {{ t('mobile_authorize.confirm') }}
      </button>
      <button v-if="verification?.methods.includes('passkey') && passkeyAvailable" type="button" :disabled="busy"
        class="rounded bg-primary-600 px-4 py-2 text-white" @click="confirm('passkey')">
        {{ t('mobile_authorize.passkey') }}
      </button>
      <form v-if="verification?.methods.includes('totp')" class="space-y-2" @submit.prevent="confirm('totp')">
        <label class="block space-y-2">
          <span>{{ t('mobile_authorize.totp') }}</span>
          <input v-model="code" :disabled="busy" required inputmode="numeric" autocomplete="one-time-code" maxlength="6"
            pattern="[0-9]{6}" class="block w-full rounded border border-current px-3 py-2">
        </label>
        <button type="submit" :disabled="busy" class="rounded bg-primary-600 px-4 py-2 text-white">{{ t('mobile_authorize.confirm') }}</button>
      </form>
      <form v-if="verification?.methods.includes('password')" class="space-y-2" @submit.prevent="confirm('password')">
        <label class="block space-y-2">
          <span>{{ t('mobile_authorize.password') }}</span>
          <input v-model="password" :disabled="busy" required type="password" autocomplete="current-password" class="block w-full rounded border border-current px-3 py-2">
        </label>
        <button type="submit" :disabled="busy" class="rounded bg-primary-600 px-4 py-2 text-white">{{ t('mobile_authorize.confirm') }}</button>
        <a href="/forgot" class="ml-3 underline">{{ t('mobile_authorize.set_password') }}</a>
      </form>
      <p v-if="verification && !passkeyAvailable && verification.methods.every(method => method === 'passkey')" role="alert">
        {{ t('mobile_authorize.methods_unavailable') }}
      </p>
      <button v-if="verification" type="button" :disabled="busy" class="underline" @click="verification = undefined">
        {{ t('mobile_authorize.change_company') }}
      </button>
    </template>
  </main>
</template>
