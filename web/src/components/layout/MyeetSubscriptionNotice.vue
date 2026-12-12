<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import EmptyState from '@/components/ui/EmptyState.vue'
import { btnFilled, btnOutline, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { authApi } from '@/api/auth'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { navigateFullPage } from '@/workspace/fullPageNavigation'
import { formatDate } from '@/composables/useFormat'

const props = defineProps<{ compact?: boolean }>()

const { t } = useI18n()
const auth = useAuthStore()
const suppliers = useSupplierStore()
// Ochranná lhůta jen pro čtení u aktuální firmy; zablokovaná firma má přednost.
const readonlyUntil = computed(() => auth.myeetCompanyBlocked ? null : suppliers.currentSupplier?.myeet_readonly_until ?? null)
const readonlyDate = computed(() => readonlyUntil.value ? formatDate(new Date(readonlyUntil.value * 1000).toISOString()) : '')
const pending = ref<'renew' | 'check' | null>(null)
const error = ref<'renew' | 'check' | null>(null)
const stillBlocked = ref(false)

async function renew() {
  if (pending.value || !auth.myeetRenewalAvailable) return
  pending.value = 'renew'
  error.value = null
  stillBlocked.value = false
  try {
    const url = new URL(await authApi.renewMyeetSubscription())
    if (url.protocol !== 'https:' || url.pathname !== '/akce' || !/^\?t=[a-f0-9]{48}$/.test(url.search)
        || url.username || url.password || url.hash) {
      throw new Error('Invalid renewal destination.')
    }
    navigateFullPage(url)
  } catch {
    error.value = 'renew'
    pending.value = null
  }
}

async function checkAccess() {
  if (pending.value) return
  pending.value = 'check'
  error.value = null
  stillBlocked.value = false
  try {
    if (!await auth.refresh()) {
      error.value = 'check'
    } else if (auth.myeetCompanyBlocked) {
      stillBlocked.value = true
    } else {
      navigateFullPage('/', 'replace')
    }
  } finally {
    pending.value = null
  }
}

function resumeAfterNavigation(event: PageTransitionEvent) {
  if (!event.persisted) return
  pending.value = null
  if (props.compact) void auth.refresh()
  else void checkAccess()
}

onMounted(() => window.addEventListener('pageshow', resumeAfterNavigation))
onUnmounted(() => window.removeEventListener('pageshow', resumeAfterNavigation))
</script>

<template>
  <div v-if="compact" class="mb-3 rounded-lg border border-warning-300 bg-warning-50 px-3 py-2 text-sm text-warning-800 sm:mb-5 sm:px-4" data-myeet-subscription="banner">
    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
      <p class="flex min-w-0 items-center gap-2" role="status">
        <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.lock" /></svg>
        <span v-if="readonlyUntil" data-myeet-subscription="readonly">
          {{ t('myeet_subscription.readonly_title', { date: readonlyDate }) }}
          {{ auth.myeetRenewalAvailable ? t('myeet_subscription.readonly_owner_message') : t('myeet_subscription.readonly_member_message') }}
        </span>
        <template v-else>{{ t('myeet_subscription.title') }}</template>
      </p>
      <button v-if="auth.myeetRenewalAvailable" type="button" :class="btnOutlineSm('warning')" :disabled="pending !== null" @click="renew">
        <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
        {{ pending === 'renew' ? t('myeet_subscription.opening_payment') : t('myeet_subscription.renew') }}
      </button>
    </div>
    <p v-if="error === 'renew'" class="mt-1 text-danger-700" role="alert">{{ t('myeet_subscription.renew_failed') }}</p>
  </div>

  <section v-else class="mx-auto w-full max-w-2xl px-1 pb-8 pt-3 sm:pt-8" aria-labelledby="myeet-subscription-heading" data-myeet-subscription="page">
    <h1 id="myeet-subscription-heading" class="mb-4 text-xl font-semibold text-neutral-800 sm:text-2xl">
      {{ t('myeet_subscription.heading') }}
    </h1>
    <EmptyState boxed accent="warning" icon="lock" :title="t('myeet_subscription.title')"
      :message="auth.myeetRenewalAvailable ? t('myeet_subscription.owner_message') : t('myeet_subscription.member_message')">
      <template #actions>
        <button v-if="auth.myeetRenewalAvailable" type="button" :class="btnFilled()" :disabled="pending !== null" @click="renew">
          <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
          {{ pending === 'renew' ? t('myeet_subscription.opening_payment') : t('myeet_subscription.renew') }}
        </button>
        <button type="button" :class="btnOutline()" :disabled="pending !== null" @click="checkAccess">
          <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
          {{ pending === 'check' ? t('myeet_subscription.checking') : t('myeet_subscription.check') }}
        </button>
        <RouterLink v-if="suppliers.hasSupplier" to="/" :class="btnOutline()">
          <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevronRight" /></svg>
          {{ t('myeet_subscription.continue') }}
        </RouterLink>
      </template>
    </EmptyState>
    <p v-if="error" class="mt-3 text-center text-sm text-danger-700" role="alert">
      {{ error === 'renew' ? t('myeet_subscription.renew_failed') : t('myeet_subscription.check_failed') }}
    </p>
    <p v-else-if="stillBlocked" class="mt-3 text-center text-sm text-neutral-600" role="status">
      {{ t('myeet_subscription.still_blocked') }}
    </p>
  </section>
</template>
