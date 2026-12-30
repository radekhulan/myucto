<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { resolveInstanceAlerts } from '@/api/instanceAlert'
import { ICONS } from '@/components/ui/buttonStyles'
import WriteTokensLicenseNotice from '@/components/settings/WriteTokensLicenseNotice.vue'
import WorkspaceNavLink from '@/components/workspace/WorkspaceNavLink.vue'

const props = defineProps<{ canManage: boolean }>()
const { t } = useI18n()
const auth = useAuthStore()
const orderUrl = 'https://myucto.cz/objednavka'

const writeTokens = computed(() => {
  const lic = auth.license
  return props.canManage && !auth.isDemo && lic?.write_tokens_read_only_from ? lic : null
})

/** Rozsah překročily jen API tokeny. Licence se obnovuje dál, omezí se jen zápis tokenů. */
const onlyTokensOver = computed(() => {
  const lic = auth.license
  return !!lic?.write_tokens_read_only_from
    && lic.users_active - (lic.write_token_seats ?? 0) <= lic.users_licensed
    && (lic.max_companies === null || lic.companies_active <= lic.max_companies)
})

const banner = computed(() => {
  const lic = auth.license
  if (!lic || auth.isDemo) return null
  if (lic.state !== 'overage' && resolveInstanceAlerts({
    managed: auth.isManagedInstallation,
    storageExhausted: false,
    licenseState: lic.state,
    subscriptionState: lic.subscription_state,
  }).includes('unpaid')) return null

  if (lic.state === 'trial_expired' || lic.state === 'degraded') {
    const trial = lic.state === 'trial_expired'
    return {
      variant: 'free',
      text: trial ? t('license.banner_trial_expired') : t('license.banner_degraded'),
      link: trial ? t('license.banner_modules') : t('license.banner_renew'),
    }
  }

  const now = Math.floor(Date.now() / 1000)
  if (lic.state === 'trial') {
    if (!lic.trial_ends_at) return null
    const daysLeft = Math.max(Math.ceil((lic.trial_ends_at - now) / 86400), 0)
    // Bez licence je banner vidět po celé zkušební období, ke konci jako varování.
    return { variant: daysLeft <= 5 ? 'warning' : 'primary', text: t('license.banner_trial', { days: daysLeft }, daysLeft) }
  }
  if (lic.state === 'overage') {
    if (onlyTokensOver.value) return null
    const daysLeft = lic.overage_deadline ? Math.max(Math.ceil((lic.overage_deadline - now) / 86400), 0) : null
    const base = daysLeft !== null ? t('license.banner_overage', { days: daysLeft }) : t('license.banner_overage_nodeadline')
    // Zpřehlednění: kolik aktivních uživatelů / firem vs. licencováno.
    const parts: string[] = []
    if (lic.users_licensed > 0) parts.push(t('license.counts_users', { active: lic.users_active, licensed: lic.users_licensed }))
    if (lic.max_companies !== null) parts.push(t('license.counts_companies', { active: lic.companies_active, licensed: lic.max_companies }))
    return { variant: 'warning', text: parts.length ? `${base} ${parts.join(' · ')}` : base }
  }
  return null
})

const shortText = computed(() => banner.value?.text.split(/ [-—] /)[0].replace(/[.\s]+$/, '') ?? '')
</script>

<template>
  <WriteTokensLicenseNotice
    v-if="writeTokens" class="mb-3 sm:mb-5"
    :read-only-from="writeTokens.write_tokens_read_only_from!"
    :active="writeTokens.users_active" :licensed="writeTokens.users_licensed" can-manage
  />
  <div
    v-if="banner?.variant === 'free'"
    role="status" data-license-free
    class="mb-3 md:mb-3.5 flex items-center gap-1.5 md:gap-2 rounded-lg border border-primary-100 bg-primary-50/70 px-2 md:px-3 text-xs md:text-[13px] text-neutral-600"
  >
    <svg class="size-4 shrink-0 text-primary-500 max-[360px]:hidden" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
      <circle cx="12" cy="12" r="9" />
      <path d="M12 11v5m0-9v1" stroke-linecap="round" />
    </svg>
    <div>
      <strong class="font-medium text-neutral-800">{{ t('license.banner_free') }}</strong>
      <span class="md:ml-1 max-md:sr-only">{{ banner.text }}</span>
    </div>
    <WorkspaceNavLink
      :to="canManage ? '/activation/purchase' : orderUrl" :external="!canManage"
      class="ml-auto inline-flex shrink-0 items-center gap-0.5 min-h-[34px] font-medium text-primary-700 hover:underline"
    >
      {{ banner.link }}
      <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path :d="ICONS.chevronRight" />
      </svg>
    </WorkspaceNavLink>
  </div>
  <div
    v-else-if="banner"
    class="mb-3 sm:mb-5 rounded-lg border px-3 py-2 sm:px-4 sm:py-3 text-xs sm:text-sm flex flex-wrap items-center justify-between gap-x-2 gap-y-1"
    :class="banner.variant === 'warning' ? 'border-warning-300 bg-warning-50 text-warning-800' : 'border-primary-200 bg-primary-50 text-primary-800'"
  >
    <span class="max-md:hidden">{{ banner.text }}</span>
    <span class="hidden max-md:inline font-medium">{{ shortText }}</span>
    <span class="flex flex-wrap items-center gap-x-4 gap-y-1">
      <a v-if="auth.license?.state === 'trial'" :href="orderUrl" target="_blank" rel="noopener" class="font-medium underline whitespace-nowrap" data-license-buy>
        {{ t('license.banner_buy_web') }}
      </a>
      <WorkspaceNavLink v-if="canManage" to="/activation/purchase" class="font-medium underline whitespace-nowrap max-md:hidden">
        {{ auth.license?.state === 'overage' ? t('license.banner_upgrade_cta') : t('license.banner_cta') }}
      </WorkspaceNavLink>
    </span>
  </div>
</template>
