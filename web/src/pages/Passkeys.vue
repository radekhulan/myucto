<script setup lang="ts">
import { computed, nextTick, onMounted, ref, useId } from 'vue'
import { promptDialog } from '@/composables/useConfirmDialog'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { advanceCanonicalDomainLoginSession, canonicalDomainLoginSessionCsrf } from '@/security/domainLogin'
import { authApi, type PasskeyCredential, type RecoveryCodeStatus } from '@/api/auth'
import { createCredential, getCredential, isWebAuthnAvailable, webAuthnErrorKey } from '@/security/webauthn'
import { isPasskeyTestable, testRegisteredPasskey, type PasskeyTestOutcome } from '@/security/passkeyTest'
import { useAuthStore } from '@/stores/auth'
import { useSessionSecurityStore } from '@/stores/sessionSecurity'
import RecoveryCodes from '@/components/security/RecoveryCodes.vue'
import SsoStepUpOption from '@/components/security/SsoStepUpOption.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import { useSsoStepUp } from '@/composables/useSsoStepUp'
import { useSsoEnforcement } from '@/composables/useSsoEnforcement'
import { hasStrongProvider, takeSsoStepUpProof } from '@/security/oidc'

const { t } = useI18n()
const route = useRoute()
const emit = defineEmits<{ registered: [] }>()
const auth = useAuthStore()
// Volba ověření přes Microsoft jen tam, kde je silný poskytovatel zapnutý.
const ssoStrongEnabled = computed(() => hasStrongProvider(auth.setupStatus?.sso_providers, 'entra'))
const { passwordAllowed } = useSsoEnforcement()
const sessionSecurity = useSessionSecurityStore()
const pageId = useId()
const list = ref<PasskeyCredential[]>([])
const label = ref('')
const currentPassword = ref('')
const totpCode = ref('')
const recoveryCode = ref('')
// Session ze záložního kódu: nefunkční klíč by systémový dialog jen zamítl,
// takže se rovnou nabídne potvrzení dalším záložním kódem.
const useRecovery = ref(auth.recoveryLoginPending === true)
const recoveryRemaining = ref(0)
const recoveryStatus = ref<RecoveryCodeStatus | null>(null)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const passkeySupported = isWebAuthnAvailable()
// Ověření přes Microsoft: proof k registraci čeká na další „Přidat", odebrání
// klíče se po návratu dokončí samo. Nabízí se hlavně tomu, kdo klíč nemá po ruce.
const ssoAvailable = useSsoStepUp('passkey.register').available
const ssoRegisterProof = ref('')
const ssoRevokeId = ref<number | null>(null)

// Politika MFA ze serveru: `allowed_mfa_methods` říká, ČÍM se smí ověřovat, a
// `require_mfa`, jestli je silný faktor povinný. Stránka to dřív ignorovala,
// takže nabízela operace, které API vzápětí odmítlo (403 mfa_method_not_allowed,
// 400 „Nepovolený účel ověření", 409 last_mfa_factor) — a u posledního faktoru
// až POTÉ, co uživatel prošel celou ceremonií nebo spotřeboval TOTP kód.
const passkeyAllowed = computed(() => auth.allowedMfaMethods.includes('passkey'))
const totpAllowed = computed(() => auth.allowedMfaMethods.includes('totp'))

const hasTotp = computed(() => auth.user?.totp_enabled === true)
// TOTP jde k ověření použít, jen když ho uživatel má A politika ho připouští.
const totpUsable = computed(() => hasTotp.value && totpAllowed.value)
const totpCodeValid = computed(() => /^\d{6}$/.test(totpCode.value))
// Step-up umí jen passkey nebo TOTP. Dokud uživatel žádnou passkey nemá, je TOTP
// jediný použitelný faktor — tedy povinný, ne „volitelná alternativa". Jakmile
// nějakou passkey má, může se ověřit jí a kód je skutečně volitelný.
const totpRequired = computed(() => totpUsable.value && list.value.length === 0)

// Kolik povolených silných faktorů uživateli zbyde po odebrání jednoho klíče.
// Při povinném MFA server poslední faktor odebrat nedovolí (409 last_mfa_factor),
// takže tlačítko zamkneme rovnou — dřív se to uživatel dozvěděl až po step-upu.
const revokeBlocked = computed(() =>
  auth.requireMfa
  && list.value.length === 1
  && !(totpAllowed.value && hasTotp.value)
)

/**
 * Čím se dá potvrdit odebrání klíče. Prázdné = ničím, operace je zablokovaná.
 * Záložní kód server pro odebrání i registraci klíče přijme bez ohledu na
 * `allowed_mfa_methods` — je to cesta ven, když klíč nefunguje.
 */
const stepUpMethods = computed<Array<'passkey' | 'totp' | 'recovery'>>(() => {
  const methods: Array<'passkey' | 'totp' | 'recovery'> = []
  if (passkeyAllowed.value && passkeySupported && list.value.length > 0) methods.push('passkey')
  if (totpUsable.value) methods.push('totp')
  if (recoveryRemaining.value > 0) methods.push('recovery')
  return methods
})
const recoveryCodeFilled = computed(() => useRecovery.value && recoveryCode.value.trim() !== '')

async function load() {
  list.value = await authApi.passkeys()
  recoveryStatus.value = list.value.length > 0 || auth.user?.totp_enabled
    ? await authApi.recoveryCodeStatus().catch(() => null)
    : null
  recoveryRemaining.value = recoveryStatus.value?.remaining ?? 0
  if (recoveryRemaining.value === 0) useRecovery.value = false
}

// Klíč, který se dlouho nepoužil, zatímco se uživatel přihlašuje záložními
// kódy, zřejmě nefunguje (typicky zůstal v jiném prohlížeči nebo počítači).
const loggingInWithRecovery = computed(() =>
  auth.user?.auth_method === 'recovery'
  || (recoveryStatus.value?.recent_recovery_logins?.count ?? 0) > 0
)
const staleDays = computed(() => recoveryStatus.value?.stale_passkey_days ?? 14)

function staleSince(item: PasskeyCredential): string | null {
  if (!loggingInWithRecovery.value) return null
  const reference = item.last_used_at ?? item.created_at
  if (!reference) return null
  const at = new Date(`${reference.replace(' ', 'T').replace(/Z$/, '')}Z`).getTime()
  if (Number.isNaN(at) || Date.now() - at < staleDays.value * 86_400_000) return null
  // Stejný tvar jako datum vytvoření a použití v řádku klíče.
  return reference.replace('T', ' ').slice(0, 10)
}

/** Výsledek zkušebního ověření převede na hlášku; `false` = klíč byl odvolán. */
function applyTestOutcome(outcome: PasskeyTestOutcome): boolean {
  if (outcome === 'revoked') {
    error.value = t('passkeys.test_revoked')
    return false
  }
  if (outcome === 'cancelled') notice.value = t('passkeys.test_cancelled')
  else if (outcome === 'verified') notice.value = t('passkeys.test_verified')
  return true
}

async function runTest(item: PasskeyCredential) {
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    const outcome = await testRegisteredPasskey(item.id)
    if (outcome === 'skipped') notice.value = t('passkeys.test_unavailable')
    else applyTestOutcome(outcome)
    if (outcome === 'revoked') {
      await auth.refresh()
      await sessionSecurity.refresh({ force: true })
    }
    await load()
  } finally {
    busy.value = false
  }
}

async function stepUp(operation: string): Promise<string> {
  if (operation === 'passkey.register' && ssoRegisterProof.value) {
    const proof = ssoRegisterProof.value
    ssoRegisterProof.value = ''
    return proof
  }
  if (recoveryCodeFilled.value) {
    const proof = await authApi.recoveryStepUp(operation, recoveryCode.value.trim())
    recoveryRemaining.value = proof.remaining
    recoveryCode.value = ''
    return proof.step_up_token
  }
  if (useRecovery.value) {
    throw new Error('recovery_code_required')
  }
  // TOTP má přednost, jen když je kód opravdu vyplněný — jinak by zapomenutý kód
  // z minulého pokusu tiše přepnul metodu ověření a operace by skončila hláškou
  // „Neplatný TOTP kód" tam, kde ji uživatel chtěl potvrdit klíčem.
  if (totpCodeValid.value && totpUsable.value) {
    return authApi.totpStepUp(operation, totpCode.value)
  }
  if (totpRequired.value || !stepUpMethods.value.includes('passkey')) {
    throw new Error('totp_code_required')
  }
  const flow = await authApi.passkeyStepUpOptions(operation)
  const credential = await getCredential(flow.public_key)
  return authApi.passkeyStepUpVerify(flow.flow_token, operation, credential)
}

async function add() {
  if (!label.value.trim() || !passkeySupported) return
  if (totpRequired.value && !totpCodeValid.value && !recoveryCodeFilled.value && !ssoRegisterProof.value) {
    error.value = t('passkeys.totp_required_error')
    return
  }
  busy.value = true
  error.value = ''
  notice.value = ''
  let registrationCompleted = false
  try {
    const authorization: { current_password?: string; step_up_token?: string } = {}
    // Účet bez faktoru se prokazuje heslem, nebo ověřením přes Microsoft (bez hesla).
    if (list.value.length > 0 || auth.user?.totp_enabled || ssoRegisterProof.value) {
      authorization.step_up_token = await stepUp('passkey.register')
    } else {
      authorization.current_password = currentPassword.value
    }
    const flow = await authApi.passkeyRegisterOptions(authorization)
    const credential = await createCredential(flow.public_key)
    const previousCsrf = canonicalDomainLoginSessionCsrf()
    const registered = await authApi.passkeyRegisterVerify(flow.flow_token, credential, label.value.trim(), previousCsrf ?? undefined)
    if (registered.csrf_token) {
      if (previousCsrf) advanceCanonicalDomainLoginSession(previousCsrf, registered.csrf_token)
      auth.setSessionCsrfToken(registered.csrf_token)
    }
    registrationCompleted = true
    // Klíč, který správce uložil, ale neumí jím ověřit, by uživatele později
    // zamkl. Ověří se hned; když neprojde, server ho sám odvolá.
    if (!applyTestOutcome(await testRegisteredPasskey(registered.credential?.id))) {
      registrationCompleted = false
    }
    await auth.refresh()
    await sessionSecurity.refresh({ force: true })
    label.value = ''
    currentPassword.value = ''
    totpCode.value = ''
    await load()
  } catch (e: any) {
    const code = e?.response?.data?.error?.code
    const ceremonyError = webAuthnErrorKey(e)
    error.value = e?.message === 'recovery_code_required'
      ? t('auth.recovery_hint')
      : e?.message === 'totp_code_required' || code === 'passkey_unavailable'
      ? t('passkeys.totp_required_error')
      : code === 'passkey_confirmation_insufficient'
      ? t('passkeys.confirmation_insufficient')
      : ceremonyError !== null
        ? t(ceremonyError)
        : e?.response?.data?.error?.message || t('passkeys.operation_failed')
  } finally {
    busy.value = false
    if (registrationCompleted) emit('registered')
  }
}

async function rename(item: PasskeyCredential) {
  const next = await promptDialog({
    title: t('passkeys.rename'),
    message: t('passkeys.rename_prompt'),
    inputLabel: t('passkeys.credential_label'),
    inputValue: item.label,
    confirmLabel: t('common.save'),
  })
  if (!next || next === item.label) return
  try {
    await authApi.passkeyRename(item.id, next)
    await load()
  } catch (e: any) {
    error.value = e?.response?.data?.error?.message || t('passkeys.operation_failed')
  }
}

async function revoke(item: PasskeyCredential, ssoProof = '') {
  if (revokeBlocked.value) return
  if (!ssoProof && stepUpMethods.value.length === 0) {
    if (ssoAvailable.value) ssoRevokeId.value = item.id
    return
  }
  if (!window.confirm(t('passkeys.revoke_confirm', { label: item.label }))) return
  busy.value = true
  error.value = ''
  ssoRevokeId.value = null
  try {
    const proof = ssoProof || await stepUp(`passkey.revoke:${item.id}`)
    await authApi.passkeyRevoke(item.id, proof)
    totpCode.value = ''
    await auth.refresh()
    await sessionSecurity.refresh({ force: true })
    await load()
  } catch (e: any) {
    // Zrušený nebo vypršelý systémový dialog není „operace se nepodařila" —
    // uživatel typicky klíč nemá po ruce a potřebuje vědět, že ho lze odebrat
    // i TOTP kódem. Bez tohohle mapování končila celá cesta u generické hlášky.
    const ceremonyError = webAuthnErrorKey(e)
    if (e?.message === 'recovery_code_required') {
      error.value = t('auth.recovery_hint')
    } else if (e?.message === 'totp_code_required') {
      error.value = t('passkeys.revoke_needs_totp')
    } else if (ceremonyError !== null) {
      error.value = totpUsable.value
        ? `${t(ceremonyError)} ${t('passkeys.revoke_totp_fallback')}`
        : t(ceremonyError)
    } else {
      error.value = e?.response?.data?.error?.message || t('passkeys.operation_failed')
    }
    if (ssoAvailable.value && !ssoProof) ssoRevokeId.value = item.id
  } finally {
    busy.value = false
  }
}

/** Návrat z ověření přes Microsoft: proof k registraci podrží, odebrání dokončí. */
async function resumeSsoStepUp() {
  const registerProof = takeSsoStepUpProof('passkey.register')
  if (registerProof) {
    ssoRegisterProof.value = registerProof
    notice.value = t('sso.step_up_done')
  }
  for (const item of list.value) {
    const proof = takeSsoStepUpProof(`passkey.revoke:${item.id}`)
    if (proof) {
      await revoke(item, proof)
      return
    }
  }
}

/** Ověření přes účet organizace v okně: dokončí rozběhnuté odebrání. */
async function revokeWithSsoProof(proof: string) {
  const item = list.value.find(candidate => candidate.id === ssoRevokeId.value)
  if (item) await revoke(item, proof)
}

onMounted(() => {
  void load().then(resumeSsoStepUp).then(async () => {
    // Odkaz „Vygenerovat nové záložní kódy" z banneru míří na sadu dole.
    if (route?.hash === '#recovery-codes') {
      await nextTick()
      document.getElementById('recovery-codes')?.scrollIntoView({ block: 'start' })
    }
  })
  // Politika chodí z /me — po tvrdém reloadu stránky nemusí být ve storu ještě
  // načtená a stránka by se rozhodovala podle prázdného seznamu metod.
  if (auth.allowedMfaMethods.length === 0) void auth.refresh()
})
</script>

<template>
  <div>
    <p class="text-sm text-neutral-500 mb-3">{{ t('passkeys.subtitle') }}</p>
    <!-- Klíč žije jen tam, kde vznikl. Sdílený účet z více počítačů je přesně
         situace, kdy „můj klíč nefunguje" a uživatel se přihlašuje záložními kódy. -->
    <div class="mb-5 rounded-md border border-primary-200 bg-primary-50 px-3 py-2 text-sm text-primary-800" data-test="passkey-device-hint">
      <p>{{ t('passkeys.device_bound_hint') }}</p>
      <p class="mt-1">{{ t('passkeys.shared_account_hint') }}</p>
    </div>
    <p v-if="!passkeySupported"
       class="mb-5 rounded-md bg-warning-50 border border-warning-300 px-3 py-2 text-sm text-warning-700">
      {{ t('passkeys.unsupported') }}
    </p>

    <p v-if="!passkeyAllowed"
       class="mb-5 rounded-md bg-warning-50 border border-warning-300 px-3 py-2 text-sm text-warning-700">
      {{ t('passkeys.method_not_allowed') }}
    </p>

    <div v-if="passkeyAllowed" class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm space-y-3 mb-5">
      <div>
        <label :for="`${pageId}-passkey-label`" class="block text-sm font-medium text-neutral-700 mb-1">
          {{ t('passkeys.credential_label') }} *
        </label>
        <input :id="`${pageId}-passkey-label`" v-model="label" type="text" maxlength="100"
               autocomplete="off" required :placeholder="t('passkeys.label_placeholder')"
               class="w-full h-10 px-3 border border-neutral-300 rounded-md" />
      </div>
      <p v-if="!passwordAllowed && list.length === 0 && !auth.user?.totp_enabled && !ssoRegisterProof"
         class="text-sm text-warning-700" data-test="passkey-needs-factor">
        {{ t('sso.local_factor_setup_unavailable') }}
      </p>
      <div v-else-if="list.length === 0 && !auth.user?.totp_enabled && !ssoRegisterProof">
        <label :for="`${pageId}-passkey-current-password`" class="block text-sm font-medium text-neutral-700 mb-1">
          {{ t('auth.current_password') }} *
        </label>
        <input :id="`${pageId}-passkey-current-password`" v-model="currentPassword"
               type="password" autocomplete="current-password" required
               class="w-full h-10 px-3 border border-neutral-300 rounded-md" />
      </div>
      <div v-if="totpUsable">
        <label :for="`${pageId}-passkey-totp`" class="block text-sm font-medium text-neutral-700 mb-1">
          {{ totpRequired ? t('passkeys.totp_label_required') : t('passkeys.totp_label') }}
        </label>
        <input :id="`${pageId}-passkey-totp`" v-model="totpCode" type="text" inputmode="numeric"
               autocomplete="one-time-code" maxlength="6" pattern="\d{6}"
               :required="totpRequired"
               :placeholder="totpRequired ? t('passkeys.totp_required_placeholder') : t('passkeys.totp_optional')"
               class="w-full h-10 px-3 border border-neutral-300 rounded-md font-mono" />
        <p v-if="totpRequired" class="text-xs text-neutral-500 mt-1">
          {{ t('passkeys.totp_required_hint') }}
        </p>
      </div>
      <SsoStepUpOption v-if="ssoStrongEnabled" operation="passkey.register"
                       :verified="ssoRegisterProof !== ''" :disabled="busy"
                       @verified="(proof: string) => { ssoRegisterProof = proof }" />
      <button type="button" @click="add"
              :disabled="busy || !label.trim() || !passkeySupported || (totpRequired && !totpCodeValid && !recoveryCodeFilled && !ssoRegisterProof)
                || (!passwordAllowed && list.length === 0 && !auth.user?.totp_enabled && !ssoRegisterProof)"
              class="h-10 px-4 bg-primary-600 hover:bg-primary-700 disabled:bg-neutral-300 text-white rounded-md font-medium">
        {{ t('passkeys.add') }}
      </button>
      <p class="text-xs text-neutral-500">{{ t('passkeys.fresh_auth_hint') }}</p>
    </div>

    <p v-if="error" class="mb-4 rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 text-sm text-danger-500">{{ error }}</p>
    <p v-else-if="notice" data-test="passkey-notice"
       class="mb-4 rounded-md bg-primary-50 border border-primary-500/40 px-3 py-2 text-sm text-primary-700">{{ notice }}</p>
    <div class="space-y-3">
      <div v-for="item in list" :key="item.id"
           class="bg-surface border border-neutral-200 rounded-lg p-4 flex items-center justify-between gap-4">
        <div>
          <div class="font-medium">{{ item.label }}</div>
          <div class="text-xs text-neutral-500 mt-1">
            {{ t('passkeys.created') }} {{ item.created_at?.replace('T', ' ').slice(0, 16) || '—' }}
            · {{ t('passkeys.last_used') }} {{ item.last_used_at?.replace('T', ' ').slice(0, 16) || t('passkeys.never_used') }}
          </div>
          <p v-if="staleSince(item)" class="text-xs text-warning-700 mt-1" data-test="passkey-stale">
            {{ t('passkeys.stale_hint', { date: staleSince(item) }) }}
          </p>
        </div>
        <div class="flex gap-3 text-sm shrink-0">
          <button v-if="isPasskeyTestable(item)" @click="runTest(item)" :disabled="busy"
                  data-test="passkey-test"
                  class="text-primary-600 hover:underline disabled:text-neutral-400 disabled:no-underline">
            {{ t('passkeys.test') }}
          </button>
          <button @click="rename(item)" class="text-primary-600 hover:underline">{{ t('passkeys.rename') }}</button>
          <button @click="revoke(item)"
                  :disabled="busy || revokeBlocked || (stepUpMethods.length === 0 && !ssoAvailable)"
                  :title="revokeBlocked ? t('passkeys.revoke_last_factor') : undefined"
                  class="text-danger-500 hover:underline disabled:text-neutral-400 disabled:no-underline">
            {{ t('passkeys.revoke') }}
          </button>
        </div>
      </div>

      <SsoStepUpOption v-if="ssoRevokeId !== null" :key="ssoRevokeId"
                       :operation="`passkey.revoke:${ssoRevokeId}`" :disabled="busy"
                       @verified="(proof: string) => revokeWithSsoProof(proof)" />

      <!-- Čím se odebrání potvrzuje. Bez tohohle uživatel netušil, že po něm
           aplikace bude chtít step-up, ani že TOTP kód z pole nahoře je plnohodnotná
           alternativa, když klíč zrovna nemá po ruce. -->
      <p v-if="list.length > 0" class="text-xs text-neutral-500">
        <template v-if="revokeBlocked">{{ t('passkeys.revoke_last_factor') }}</template>
        <template v-else-if="stepUpMethods.length === 0">{{ t('passkeys.revoke_no_method') }}</template>
        <template v-else-if="stepUpMethods.includes('totp')">{{ t('passkeys.revoke_hint_totp') }}</template>
        <template v-else>{{ t('passkeys.revoke_hint_passkey') }}</template>
      </p>
      <!-- Správce klíčů, který vrací neplatné ověření, jinak uživatele zamkne:
           klíč nejde odebrat ani přidat nový, protože obojí chce funkční klíč. -->
      <button v-if="stepUpMethods.includes('recovery')" type="button"
              data-test="passkey-toggle-recovery"
              class="text-sm text-primary-600 hover:underline"
              @click="useRecovery = !useRecovery; recoveryCode = ''; error = ''">
        {{ useRecovery ? t('passkeys.use_passkey_instead') : t('passkeys.use_recovery_instead') }}
      </button>
      <div v-if="useRecovery" class="bg-surface border border-neutral-200 rounded-lg p-4">
        <label :for="`${pageId}-passkey-recovery`" class="block text-sm font-medium text-neutral-700 mb-1">
          {{ t('auth.recovery_code') }}
        </label>
        <input :id="`${pageId}-passkey-recovery`" v-model="recoveryCode" type="text"
               autocomplete="one-time-code" data-test="passkey-recovery-code"
               class="w-full h-10 px-3 border border-neutral-300 rounded-md font-mono" />
        <p class="text-xs text-neutral-500 mt-1">{{ t('passkeys.recovery_step_up_hint') }}</p>
        <p v-if="auth.user?.auth_method === 'recovery'" class="text-xs text-neutral-500 mt-1" data-test="passkey-recovery-login-code-used">
          {{ t('passkeys.recovery_login_code_used', { remaining: recoveryRemaining }) }}
        </p>
      </div>

      <EmptyState v-if="list.length === 0" icon="lock" :title="t('passkeys.empty')"/>
    </div>

    <!-- Poslední cesta zpátky, když faktor zmizí i s telefonem. Patří sem, ne do
         zvláštní záložky: kdo řeší klíče, řeší i to, co dělat po jejich ztrátě. -->
    <RecoveryCodes id="recovery-codes" class="mt-5 scroll-mt-4" />
  </div>
</template>
