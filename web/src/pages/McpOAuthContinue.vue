<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { authApi } from '@/api/auth'
import { api } from '@/api/client'
import { getCredential, isWebAuthnAvailable, webAuthnErrorKey } from '@/security/webauthn'

interface MobileAuthorization {
  email: string
  companies: { id: number; name: string; operation: string }[]
  methods: ('passkey' | 'totp' | 'password')[]
}

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const mobilePrefix = '/api/auth/mobile/authorize?'
const mobile = ref(false)
const busy = ref(false)
const error = ref('')
const authorization = ref<MobileAuthorization>()
const companyId = ref<number>()
const password = ref('')
const code = ref('')
const deepLink = ref('')
const passkeyAvailable = isWebAuthnAvailable()
let params: Record<string, string> = {}

function showError(reason: unknown) {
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
  params = Object.fromEntries(new URLSearchParams(target.slice(mobilePrefix.length)))
  try {
    const { data } = await api.get<MobileAuthorization>('/auth/mobile/authorize', { params, suppressLoginRedirect: true })
    authorization.value = data
    companyId.value = data.companies[0]?.id
  } catch (reason) {
    showError(reason)
  } finally {
    busy.value = false
  }
})

async function confirm(method: 'passkey' | 'totp' | 'password') {
  const company = authorization.value?.companies.find(item => item.id === companyId.value)
  if (busy.value || !company || !authorization.value?.methods.includes(method)) return
  busy.value = true
  error.value = ''
  try {
    const proof: { step_up_token?: string; password?: string } = {}
    if (method === 'passkey') {
      const flow = await authApi.passkeyStepUpOptions(company.operation)
      const credential = await getCredential(flow.public_key)
      proof.step_up_token = await authApi.passkeyStepUpVerify(flow.flow_token, company.operation, credential)
    } else if (method === 'totp') {
      proof.step_up_token = await authApi.totpStepUp(company.operation, code.value.trim())
    } else {
      proof.password = password.value
    }
    const { data } = await api.post<{ redirect_url: string }>('/auth/mobile/authorize', {
      ...params,
      supplier_id: company.id,
      ...proof,
    }, { suppressLoginRedirect: true })
    const target = new URL(data.redirect_url)
    if (!['myucto:', 'myucto-dev:'].includes(target.protocol) || `${target.protocol}//${target.host}${target.pathname}` !== params.redirect_uri
      || target.username || target.password || target.hash || target.searchParams.get('state') !== params.state
      || !/^[a-f0-9]{64}$/.test(target.searchParams.get('code') ?? '')) {
      throw new Error('Invalid mobile callback')
    }
    deepLink.value = data.redirect_url
    window.location.assign(deepLink.value)
  } catch (reason) {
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
    <p v-if="busy && !authorization" role="status">{{ t('mobile_authorize.loading') }}</p>
    <a v-if="deepLink" :href="deepLink" class="inline-block rounded bg-primary-600 px-4 py-2 text-white">
      {{ t('mobile_authorize.open_app') }}
    </a>
    <template v-else-if="authorization">
      <p>{{ authorization.email }}</p>
      <p>{{ t('mobile_authorize.company_access') }}</p>
      <label class="block space-y-2">
        <span>{{ t('mobile_authorize.company') }}</span>
        <select v-model="companyId" :disabled="busy" class="block w-full rounded border px-3 py-2">
          <option v-for="company in authorization.companies" :key="company.id" :value="company.id">{{ company.name }}</option>
        </select>
      </label>
      <button v-if="authorization.methods.includes('passkey') && passkeyAvailable" type="button" :disabled="busy"
        class="rounded bg-primary-600 px-4 py-2 text-white" @click="confirm('passkey')">
        {{ t('mobile_authorize.passkey') }}
      </button>
      <form v-if="authorization.methods.includes('totp')" class="space-y-2" @submit.prevent="confirm('totp')">
        <label class="block space-y-2">
          <span>{{ t('mobile_authorize.totp') }}</span>
          <input v-model="code" :disabled="busy" required inputmode="numeric" autocomplete="one-time-code" maxlength="6"
            pattern="[0-9]{6}" class="block w-full rounded border px-3 py-2">
        </label>
        <button type="submit" :disabled="busy" class="rounded bg-primary-600 px-4 py-2 text-white">{{ t('mobile_authorize.confirm') }}</button>
      </form>
      <form v-if="authorization.methods.includes('password')" class="space-y-2" @submit.prevent="confirm('password')">
        <label class="block space-y-2">
          <span>{{ t('mobile_authorize.password') }}</span>
          <input v-model="password" :disabled="busy" required type="password" autocomplete="current-password" class="block w-full rounded border px-3 py-2">
        </label>
        <button type="submit" :disabled="busy" class="rounded bg-primary-600 px-4 py-2 text-white">{{ t('mobile_authorize.confirm') }}</button>
        <a href="/forgot" class="ml-3 underline">{{ t('mobile_authorize.set_password') }}</a>
      </form>
      <p v-if="authorization.methods.length === 0 || (!passkeyAvailable && authorization.methods[0] === 'passkey' && authorization.methods.length === 1)" role="alert">
        {{ t('mobile_authorize.methods_unavailable') }}
      </p>
    </template>
  </main>
</template>
