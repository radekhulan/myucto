<script setup lang="ts">
/**
 * Navedení k obnově faktoru po přihlášení záložním kódem a varování na
 * docházející sadu kódů.
 *
 * Vzniklo z provozu: uživatel, kterému přestal fungovat přístupový klíč, se
 * týdny přihlašoval záložními kódy a nový faktor si nezřídil, protože cestu
 * v profilu neobjevil. Proto:
 *
 *  - **Session ze záložního kódu** dostane výrazný pruh, který pro tuto session
 *    nejde zavřít. Zmizí, až si uživatel zřídí nový přístupový klíč nebo TOTP
 *    (`recovery_login.factor_restored` z `/api/auth/me`).
 *  - **Docházející sada** (nejvýš tři kódy, i žádný) má mírnější pruh, který
 *    lze do konce relace prohlížeče skrýt. Při dalším úbytku kódů se vrátí.
 *
 * Stav chodí z auth store, komponenta sama nic nenačítá: běží v layoutu na
 * každé stránce.
 */
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { isWebAuthnAvailable } from '@/security/webauthn'
import { btnFilled, btnOutline, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'

const { t } = useI18n()
const auth = useAuthStore()
const passkeySupported = isWebAuthnAvailable()

const DISMISS_KEY = 'myinvoice.mfa_recovery_low_dismissed'

const remaining = computed(() => auth.user?.recovery_codes_remaining ?? 0)
const dismissStamp = computed(() => `${auth.user?.id ?? 0}:${remaining.value}`)

function readDismissed(): string | null {
  try {
    return sessionStorage.getItem(DISMISS_KEY)
  } catch {
    return null
  }
}
const dismissed = ref(readDismissed())

const mode = computed<'recovery' | 'low' | null>(() => {
  if (!auth.user || auth.isInstanceAdmin) return null
  if (auth.recoveryLoginPending) return 'recovery'
  if (auth.recoveryCodesLow && dismissed.value !== dismissStamp.value) return 'low'
  return null
})

const canAddPasskey = computed(() => passkeySupported && auth.allowedMfaMethods.includes('passkey'))
const canEnableTotp = computed(() => auth.allowedMfaMethods.includes('totp') && auth.user?.totp_enabled !== true)

const passkeysLink = { path: '/profile/password', query: { tab: 'passkeys' } }
const totpLink = { path: '/profile/password', query: { tab: 'totp' } }
const recoveryCodesLink = { path: '/profile/password', query: { tab: 'passkeys' }, hash: '#recovery-codes' }

function dismiss() {
  dismissed.value = dismissStamp.value
  try {
    sessionStorage.setItem(DISMISS_KEY, dismissStamp.value)
  } catch {
    // Bez sessionStorage se pruh skryje jen do dalšího načtení stránky.
  }
}
</script>

<template>
  <div v-if="mode === 'recovery'" role="alert" data-mfa-recovery-banner="recovery"
       class="mb-5 rounded-lg border border-danger-500/40 bg-danger-50 px-4 py-3 text-sm text-danger-700 space-y-2">
    <p class="font-semibold">{{ t('mfa_recovery.banner_title') }}</p>
    <p>
      {{ t('mfa_recovery.banner_remaining', remaining) }}
      {{ t('mfa_recovery.banner_text') }}
    </p>
    <p v-if="remaining > 0" class="text-xs opacity-90" data-test="mfa-recovery-step-up-hint">
      {{ t('mfa_recovery.banner_step_up_hint') }}
    </p>
    <p v-else class="text-xs font-medium" data-test="mfa-recovery-no-codes">
      {{ t('mfa_recovery.banner_no_codes') }}
    </p>
    <div class="flex flex-wrap gap-2 pt-1">
      <RouterLink v-if="canAddPasskey" :to="passkeysLink" :class="btnFilled('primary')"
                  class="whitespace-nowrap" data-test="mfa-recovery-add-passkey">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.key" /></svg>
        {{ t('mfa_recovery.add_passkey') }}
      </RouterLink>
      <RouterLink v-if="canEnableTotp" :to="totpLink" :class="btnOutline('primary')"
                  class="whitespace-nowrap" data-test="mfa-recovery-enable-totp">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.lock" /></svg>
        {{ t('mfa_recovery.enable_totp') }}
      </RouterLink>
      <RouterLink :to="recoveryCodesLink" :class="btnOutline('neutral')" :title="t('mfa_recovery.regenerate_after_factor')"
                  class="whitespace-nowrap" data-test="mfa-recovery-regenerate">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
        {{ t('mfa_recovery.regenerate') }}
      </RouterLink>
    </div>
  </div>

  <div v-else-if="mode === 'low'" role="status" data-mfa-recovery-banner="low"
       class="mb-5 rounded-lg border border-warning-300 bg-warning-50 px-4 py-3 text-sm text-warning-800 flex flex-wrap items-center justify-between gap-2">
    <span class="min-w-0">{{ t('mfa_recovery.low_text', remaining) }}</span>
    <span class="flex flex-wrap items-center gap-2">
      <RouterLink :to="recoveryCodesLink" :class="btnOutlineSm('warning')" class="whitespace-nowrap" data-test="mfa-recovery-low-regenerate">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
        {{ t('mfa_recovery.regenerate') }}
      </RouterLink>
      <button type="button" :class="btnOutlineSm('neutral')" class="whitespace-nowrap" data-test="mfa-recovery-low-dismiss" @click="dismiss">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
        {{ t('mfa_recovery.low_dismiss') }}
      </button>
    </span>
  </div>
</template>
