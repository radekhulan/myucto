<script setup lang="ts">
import { ref, computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { updateApi, type ReleaseChanges, type UpdateStatus, type UpdatePreflight } from '@/api/update'
import { systemApi, type HealthResponse, type HealthWarning } from '@/api/client'
import { ICONS, btnFilled, btnOutline, type ActionIcon } from '@/components/ui/buttonStyles'
import LocalTabs from '@/components/ui/LocalTabs.vue'
import ReleaseList from '@/components/updates/ReleaseList.vue'
import ReleaseNotes from '@/components/updates/ReleaseNotes.vue'
import UpdateHistory from '@/components/updates/UpdateHistory.vue'
import UpdateNotifications from '@/components/updates/UpdateNotifications.vue'
import { useSessionAwarePolling } from '@/composables/useSessionAwarePolling'

type UpdateTab = 'overview' | 'history' | 'notifications'

const { t, te } = useI18n()
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()

const status = ref<UpdateStatus | null>(null)
const health = ref<HealthResponse | null>(null)
const checking = ref(false)
const triggering = ref(false)
const cancelling = ref(false)
const triggerResult = ref<{
  status: string
  message?: string
  instructions?: string[]
  blockers?: string[]
} | null>(null)
const errorMsg = ref<string | null>(null)
const preflight = ref<UpdatePreflight | null>(null)

const pollingEnabled = ref(true)

const isAdmin = computed(() => auth.isSuperadmin)

/**
 * Spravovaná instalace (H-02) — verzi nasazuje provozovatel. Tlačítka tady
 * nemizí bez vysvětlení: uživatel musí vidět, že to řeší někdo jiný, ne že to
 * nefunguje. Backend to navíc odmítá i bez UI (409 `managed_installation`).
 */
const isManaged = computed(() => auth.isManagedInstallation)

/**
 * Docker: host-side watcher se nehlásí (neběží, nebo starší verze bez heartbeatu).
 * Bez něj tlačítko Aktualizovat jen zařadí upgrade do fronty, proto upozorníme
 * předem a nabídneme registraci služby nebo ruční aktualizaci.
 */
const watcherMissing = computed(
  () =>
    !isManaged.value &&
    status.value?.environment === 'docker' &&
    !!status.value.docker_watcher &&
    !status.value.docker_watcher.alive,
)

/** Příznak upgradu čeká a watcher na hostu neodpovídá: aktualizace jen ručně. */
const watcherStalled = computed(
  () => !isManaged.value && status.value?.upgrade_watcher_stalled === true,
)

const watcherCommands = computed(() => [
  { label: t('updates.watcher_cmd_install'), cmd: 'sudo bash cmd/docker-install-watcher.sh' },
  { label: t('updates.watcher_cmd_install_standalone'), cmd: 'sudo ./docker-install-watcher.sh' },
  { label: t('updates.watcher_cmd_manual'), cmd: 'bash cmd/docker-update.sh' },
  {
    label: t('updates.watcher_cmd_windows'),
    cmd: 'pwsh -NoProfile -ExecutionPolicy Bypass -File cmd\\docker-update.ps1',
  },
])

/** Nativní instalace umí update provést sama (Docker jede přes host watcher). */
const nativeAuto = computed(
  () => status.value?.environment === 'native' && preflight.value?.ok === true,
)

async function load(signal?: AbortSignal) {
  errorMsg.value = null
  try {
    const [nextStatus, nextHealth] = await Promise.all([
      updateApi.status(signal),
      systemApi.health(signal),
    ])
    status.value = nextStatus
    health.value = nextHealth
    // Cache je stale (>24h, prázdná, nebo `latest < current`) → background refresh,
    // aby uživatel nemusel mačkat "Zkontrolovat nyní" sám. Tichý fail je OK.
    // Ve spravované instalaci se neptáme vůbec — backend refresh i preflight
    // odmítá a jediné, co by z toho bylo, je 409 v konzoli.
    if (nextStatus.cache_stale && !checking.value && !isManaged.value) {
      void backgroundRefresh()
    }
    // Preflight jen u nativní instalace s dostupným updatem — zapisuje probe
    // soubory, takže ho nechceme na každém pollu. Tichý fail: UI pak nabídne
    // ruční postup.
    if (
      nextStatus.environment === 'native' &&
      nextStatus.has_update &&
      nextStatus.latest &&
      preflight.value === null &&
      !isManaged.value
    ) {
      try {
        preflight.value = await updateApi.preflight(nextStatus.latest, signal)
      } catch {
        /* ponech null — zobrazí se ruční postup */
      }
    }
  } catch (e: unknown) {
    errorMsg.value = (e as Error)?.message ?? 'Failed to load status'
  }
}

async function backgroundRefresh() {
  if (checking.value) return
  checking.value = true
  try {
    status.value = await updateApi.refresh()
  } catch {
    // tiché selhání — UI dál ukazuje cache + tlačítko "Zkontrolovat nyní"
  } finally {
    checking.value = false
  }
}

async function refresh() {
  if (checking.value) return
  checking.value = true
  errorMsg.value = null
  try {
    status.value = await updateApi.refresh()
  } catch (e: unknown) {
    errorMsg.value = (e as Error)?.message ?? 'Refresh failed'
  } finally {
    checking.value = false
  }
}

async function triggerUpgrade() {
  if (!status.value?.latest || triggering.value) return
  const question = nativeAuto.value
    ? t('updates.trigger_native_confirm', { version: status.value.latest })
    : t('updates.trigger_update', { version: status.value.latest }) + '?'
  if (!confirm(question)) return
  triggering.value = true
  triggerResult.value = null
  try {
    const r = await updateApi.trigger(status.value.latest)
    triggerResult.value = r
    // Pro Docker: po queue startuj polling, ať vidíme result.json až watcher dojede
    if (r.status === 'queued') {
      pollingEnabled.value = true
    } else {
      await load()
    }
  } catch (e: unknown) {
    errorMsg.value = (e as Error)?.message ?? 'Trigger failed'
  } finally {
    triggering.value = false
  }
}

async function cancelStuckUpgrade() {
  if (cancelling.value) return
  if (!confirm(t('updates.cancel_stuck_confirm'))) return
  cancelling.value = true
  errorMsg.value = null
  try {
    await updateApi.cancel()
    pollingEnabled.value = false
    triggerResult.value = null
    await load()
  } catch (e: unknown) {
    errorMsg.value = (e as Error)?.message ?? 'Cancel failed'
  } finally {
    cancelling.value = false
  }
}

async function pollUpdate(signal: AbortSignal) {
  await load(signal)
  const running = status.value?.upgrade_in_progress === true
  pollingEnabled.value = running
  // „Zařazeno do fronty" je jen překlenutí, než worker začne hlásit průběh.
  // Jakmile doběhne, platný stav ukazuje panel s výsledkem — bez tohohle by
  // hláška o zařazení visela vedle něj až do reloadu stránky.
  if (!running && triggerResult.value?.status === 'queued' && status.value?.last_upgrade_result) {
    triggerResult.value = null
  }
}

useSessionAwarePolling(pollUpdate, 5000, pollingEnabled)

const tab = computed<UpdateTab>({
  get: () => route.query.tab === 'history' || route.query.tab === 'notifications' ? route.query.tab : 'overview',
  set: key => { void router.replace({ query: { ...route.query, tab: key === 'overview' ? undefined : key } }) },
})
const tabs = computed<{ key: UpdateTab; label: string; icon: ActionIcon }[]>(() => [
  { key: 'overview', label: t('updates.tab_overview'), icon: 'download' },
  { key: 'history', label: t('updates.tab_history'), icon: 'clock' },
  { key: 'notifications', label: t('updates.tab_notifications'), icon: 'send' },
])

/** Přehled všech vydání mezi běžící a dostupnou verzí. */
const changes = ref<ReleaseChanges | null>(null)
watch(
  () => status.value?.has_update ? `${status.value.current}:${status.value.latest}:${status.value.last_check_at}` : null,
  async key => {
    if (!key || !status.value?.latest) { changes.value = null; return }
    try { changes.value = await updateApi.changes(status.value.current, status.value.latest) } catch { changes.value = null }
  },
  { immediate: true },
)

const healthWarnings = computed<HealthWarning[]>(() => {
  const warnings = health.value?.warnings ?? []
  const appUrl = health.value?.configuration?.app_url
  if (!appUrl || appUrl.state === 'webauthn_ready') return warnings

  return [
    {
      code: 'app_url_configuration',
      message: '',
      reason_code: appUrl.reason_code,
    },
    // Neplatné app.url je současně příčinou obecného WebAuthn warningu.
    // Jeden konkrétní návod je pro správce srozumitelnější než dvě duplicity.
    ...warnings.filter(warning => warning.code !== 'webauthn_configuration'),
  ]
})

function warningTitle(warning: HealthWarning): string {
  if (warning.code === 'secret_encryption_key') return t('updates.warning_secret_key_title')
  if (warning.code === 'webauthn_configuration') return t('updates.warning_webauthn_title')
  if (warning.code === 'app_url_configuration') return t('updates.warning_app_url_title')
  if (warning.code === 'session_cookie_insecure') return t('updates.warning_cookie_insecure_title')
  if (warning.code === 'app_env_development') return t('updates.warning_env_development_title')
  if (warning.code === 'payroll_hash_key_fallback') return t('updates.warning_payroll_hash_key_title')
  return t('updates.warning_generic_title')
}

function warningText(warning: HealthWarning): string {
  if (warning.code === 'secret_encryption_key') return t('updates.warning_secret_key_text')
  if (warning.code === 'webauthn_configuration') return t('updates.warning_webauthn_text')
  if (warning.code === 'app_url_configuration') {
    const key = `updates.warning_${warning.reason_code}`
    return te(key) ? t(key) : t('updates.warning_app_url_invalid_origin')
  }
  if (warning.code === 'session_cookie_insecure') return t('updates.warning_cookie_insecure_text')
  if (warning.code === 'app_env_development') return t('updates.warning_env_development_text')
  if (warning.code === 'payroll_hash_key_fallback') return t('updates.warning_payroll_hash_key_text')
  return t('updates.warning_generic_text')
}

function fmtDate(s?: string | null): string {
  if (!s) return '—'
  try {
    return new Date(s).toLocaleString()
  } catch {
    return s
  }
}
</script>

<template>
  <div class="max-w-4xl mx-auto">
    <header class="mb-6">
      <h1 class="text-2xl font-semibold text-neutral-900">{{ t('updates.title') }}</h1>
      <p class="text-sm text-neutral-500 mt-0.5">{{ t('updates.subtitle') }}</p>
    </header>

    <div v-if="!isAdmin" class="rounded-md bg-warning-50 border border-warning-200 p-4 text-sm text-warning-800">
      {{ t('updates.no_admin') }}
    </div>

    <LocalTabs v-else v-model="tab" :items="tabs" :label="t('updates.title')">
    <UpdateHistory v-if="tab === 'history'" class="mt-5" />
    <UpdateNotifications v-else-if="tab === 'notifications'" class="mt-5" />
    <div v-else-if="status" class="mt-5 space-y-6">
      <!-- Stav: aktuální vs. poslední -->
      <section v-if="healthWarnings.length" class="rounded-lg border border-warning-300 bg-warning-50/40 p-5">
        <h2 class="text-lg font-semibold text-warning-900">{{ t('updates.warnings_title') }}</h2>
        <ul class="mt-2 space-y-2">
          <li
            v-for="warning in healthWarnings"
            :key="`${warning.code}:${warning.message}`"
            class="rounded-md border border-warning-200 bg-warning-50 px-3 py-2 text-sm text-warning-900"
          >
            <div class="font-medium">{{ warningTitle(warning) }}</div>
            <div class="text-warning-800">{{ warningText(warning) }}</div>
          </li>
        </ul>
      </section>

      <section
        class="rounded-lg border p-5"
        :class="status.has_update
          ? 'border-primary-300 bg-primary-50/40'
          : 'border-neutral-200 bg-surface'"
      >
        <div class="flex flex-wrap items-baseline justify-between gap-4">
          <div>
            <div class="text-xs uppercase tracking-wider text-neutral-500">{{ t('updates.current_version') }}</div>
            <div class="text-3xl font-semibold text-neutral-900 leading-tight mt-0.5">v{{ status.current }}</div>
          </div>
          <div class="text-right">
            <div class="text-xs uppercase tracking-wider text-neutral-500">{{ t('updates.latest_version') }}</div>
            <div class="text-3xl font-semibold leading-tight mt-0.5"
              :class="status.has_update ? 'text-primary-700' : 'text-neutral-900'">
              {{ status.latest ? 'v' + status.latest : t('updates.no_check_yet') }}
            </div>
          </div>
        </div>

        <div class="mt-4 flex flex-wrap items-center gap-3 text-sm">
          <span v-if="status.has_update"
            class="inline-flex items-center gap-1.5 rounded-full bg-primary-100 text-primary-700 px-3 py-1 text-xs font-medium">
            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
            {{ t('updates.update_available') }}
          </span>
          <span v-else-if="status.latest"
            class="inline-flex items-center gap-1.5 rounded-full bg-success-50 text-success-700 px-3 py-1 text-xs font-medium">
            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
            {{ t('updates.up_to_date') }}
          </span>
          <span class="text-neutral-500">
            {{ t('updates.environment') }}:
            <strong class="text-neutral-700 font-medium">
              {{ status.environment === 'docker' ? t('updates.env_docker') : t('updates.env_native') }}
            </strong>
          </span>
          <span class="text-neutral-500">
            {{ t('updates.last_check') }}: <span class="text-neutral-700">{{ fmtDate(status.last_check_at) }}</span>
          </span>
        </div>

        <div v-if="status.last_check_error"
          class="mt-3 rounded-md bg-danger-50 border border-danger-500/40 p-3 text-xs text-danger-600">
          {{ t('updates.last_check_error') }}: <span class="font-mono">{{ status.last_check_error }}</span>
        </div>

        <!--
          Spravovaná instalace: místo tlačítka „Aktualizovat" pojmenovaná
          informace. Zmizelé tlačítko bez vysvětlení vypadá jako rozbitá funkce.
        -->
        <div
          v-if="isManaged"
          class="mt-5 rounded-lg border border-neutral-200 bg-neutral-50 px-4 py-3 text-sm text-neutral-600 flex gap-2.5"
        >
          <svg class="w-4 h-4 mt-0.5 shrink-0 text-neutral-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.lock" /></svg>
          <div>
            <div class="font-medium text-neutral-800">{{ t('updates.managed_title') }}</div>
            <p class="mt-0.5">{{ t('updates.managed_desc') }}</p>
          </div>
        </div>

        <div
          v-if="watcherMissing && !status.upgrade_in_progress"
          class="mt-5 rounded-md border border-warning-200 bg-warning-50 p-3 text-sm"
          data-testid="update-watcher-missing"
        >
          <div class="font-medium text-warning-900">{{ t('updates.watcher_missing_title') }}</div>
          <p class="mt-1 text-warning-800">
            {{ status.docker_watcher?.seen && status.docker_watcher.heartbeat_at
              ? t('updates.watcher_missing_stale', { time: fmtDate(status.docker_watcher.heartbeat_at) })
              : t('updates.watcher_missing_never') }}
          </p>
          <p class="mt-2 text-warning-800">{{ t('updates.watcher_missing_hint') }}</p>
          <ul class="mt-1.5 space-y-1.5">
            <li v-for="c in watcherCommands" :key="c.cmd">
              <div class="text-xs text-warning-800">{{ c.label }}</div>
              <code class="mt-0.5 block overflow-x-auto whitespace-pre rounded bg-neutral-900 px-2 py-1 font-mono text-xs text-neutral-100">{{ c.cmd }}</code>
            </li>
          </ul>
          <a href="/manual?ch=102_Aktualizace" target="_blank" rel="noopener"
            class="mt-2 inline-block text-xs text-primary-600 hover:text-primary-800 hover:underline">
            {{ t('updates.watcher_manual_link') }} →
          </a>
        </div>

        <div class="mt-5 flex flex-wrap gap-2">
          <button
            v-if="!isManaged"
            type="button"
            @click="refresh"
            :disabled="checking"
            :class="btnOutline('neutral')"
          >
            <svg class="w-4 h-4" :class="{ 'animate-spin': checking }" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
            {{ checking ? t('updates.checking') : t('updates.check_now') }}
          </button>
          <button
            v-if="!isManaged && status.has_update && !status.upgrade_in_progress"
            type="button"
            @click="triggerUpgrade"
            :disabled="triggering"
            :class="btnFilled('warning')"
          >
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.download" /></svg>
            {{ triggering ? t('updates.triggering') : t('updates.trigger_update', { version: status.latest }) }}
          </button>
          <a v-if="status.release_url" :href="status.release_url" target="_blank" rel="noopener"
            :class="btnOutline('neutral')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
            {{ t('updates.release_on_github') }}
          </a>
        </div>
      </section>

      <!-- Trigger result -->
      <section v-if="triggerResult" class="rounded-lg border p-5"
        :class="triggerResult.status === 'queued'
          ? 'border-primary-300 bg-primary-50/40'
          : triggerResult.status === 'manual_required'
            ? 'border-neutral-300 bg-neutral-50'
            : 'border-danger-500/40 bg-danger-50/40'">
        <h2 class="text-lg font-semibold text-neutral-900">
          <template v-if="triggerResult.status === 'queued'">{{ t('updates.queued_title') }}</template>
          <template v-else-if="triggerResult.status === 'manual_required'">{{ t('updates.manual_required_title') }}</template>
          <template v-else>{{ triggerResult.status }}</template>
        </h2>
        <p v-if="triggerResult.message" class="text-sm text-neutral-700 mt-1.5">{{ triggerResult.message }}</p>
        <ul v-if="triggerResult.blockers?.length" class="mt-2 space-y-1">
          <li v-for="b in triggerResult.blockers" :key="b" class="text-sm text-warning-800 flex gap-1.5">
            <span aria-hidden="true">•</span><span>{{ b }}</span>
          </li>
        </ul>
        <div v-if="triggerResult.status === 'queued' && status.environment === 'docker'"
          class="text-xs text-neutral-600 mt-2">{{ t('updates.queued_desc') }}</div>
        <pre v-if="triggerResult.instructions?.length"
          class="mt-3 rounded-md bg-neutral-900 text-neutral-100 p-3 text-xs leading-relaxed overflow-x-auto"><code>{{ triggerResult.instructions.join('\n') }}</code></pre>
      </section>

      <!-- In-progress -->
      <section v-if="status.upgrade_in_progress"
        class="rounded-lg border border-primary-300 bg-primary-50/40 p-5">
        <h2 class="text-lg font-semibold text-neutral-900 flex items-center gap-2">
          <svg class="w-5 h-5 animate-spin text-primary-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 0 0 4.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 0 1-15.357-2m15.357 2H15"/></svg>
          {{ t('updates.in_progress_title') }}
        </h2>
        <p class="text-sm text-neutral-600 mt-1.5">
          {{ status.upgrade_progress?.mode === 'native'
            ? t('updates.in_progress_native_desc')
            : t('updates.in_progress_desc') }}
        </p>

        <!-- Nativní worker hlásí konkrétní krok — ukaž ho jako progress. -->
        <div v-if="status.upgrade_progress" class="mt-3">
          <div class="flex items-baseline justify-between gap-3 text-sm">
            <span class="font-medium text-neutral-800">{{ status.upgrade_progress.step_message }}</span>
            <span class="text-xs text-neutral-500 whitespace-nowrap">
              {{ t('updates.step_of', {
                index: status.upgrade_progress.step_index,
                count: status.upgrade_progress.step_count,
              }) }}
            </span>
          </div>
          <div class="mt-2 h-1.5 rounded-full bg-primary-100 overflow-hidden">
            <div
              class="h-full bg-primary-600 transition-all duration-500"
              :style="{ width: Math.round(
                (status.upgrade_progress.step_index / Math.max(1, status.upgrade_progress.step_count)) * 100,
              ) + '%' }"
            ></div>
          </div>
          <p class="text-xs text-neutral-500 mt-2">{{ t('updates.step_' + status.upgrade_progress.step) }}</p>
        </div>
        <div
          v-if="watcherStalled"
          class="mt-3 rounded-md border border-warning-200 bg-warning-50 p-3 text-sm"
          data-testid="update-watcher-stalled"
        >
          <div class="font-medium text-warning-900">{{ t('updates.watcher_stalled_title') }}</div>
          <p class="mt-1 text-warning-800">{{ t('updates.watcher_stalled_text') }}</p>
          <ul class="mt-1.5 space-y-1.5">
            <li v-for="c in watcherCommands" :key="c.cmd">
              <div class="text-xs text-warning-800">{{ c.label }}</div>
              <code class="mt-0.5 block overflow-x-auto whitespace-pre rounded bg-neutral-900 px-2 py-1 font-mono text-xs text-neutral-100">{{ c.cmd }}</code>
            </li>
          </ul>
          <a href="/manual?ch=102_Aktualizace" target="_blank" rel="noopener"
            class="mt-2 inline-block text-xs text-primary-600 hover:text-primary-800 hover:underline">
            {{ t('updates.watcher_manual_link') }} →
          </a>
        </div>
        <div v-if="!isManaged" class="mt-3 pt-3 border-t border-primary-200/60 flex items-center gap-3 flex-wrap">
          <button type="button" @click="cancelStuckUpgrade" :disabled="cancelling"
            :class="btnOutline('danger')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
            {{ cancelling ? '…' : t('updates.cancel_stuck') }}
          </button>
          <span class="text-xs text-neutral-500">{{ t('updates.cancel_stuck_hint') }}</span>
        </div>
      </section>

      <!-- Last result -->
      <section v-if="status.last_upgrade_result && !status.upgrade_in_progress"
        class="rounded-lg border p-5"
        :class="['applied','success'].includes(status.last_upgrade_result.status)
          ? 'border-success-300 bg-success-50/40'
          : status.last_upgrade_result.status === 'failed'
            ? 'border-danger-500/40 bg-danger-50/40'
            : 'border-warning-300 bg-warning-50/40'">
        <h2 class="text-lg font-semibold text-neutral-900">
          {{ ['applied','success'].includes(status.last_upgrade_result.status)
            ? t('updates.result_applied')
            : status.last_upgrade_result.status === 'failed'
              ? t('updates.result_failed')
              : t('updates.result_unknown') }}
        </h2>
        <div class="text-sm text-neutral-700 mt-1.5 space-y-0.5">
          <div v-if="status.last_upgrade_result.target_version">
            <span class="text-neutral-500">{{ t('updates.latest_version') }}:</span>
            v{{ status.last_upgrade_result.target_version }}
          </div>
          <div v-if="status.last_upgrade_result.applied_at">
            <span class="text-neutral-500">{{ t('updates.applied_at') }}:</span>
            {{ fmtDate(status.last_upgrade_result.applied_at) }}
          </div>
          <div v-if="status.last_upgrade_result.message" class="text-neutral-600 mt-1">
            {{ status.last_upgrade_result.message }}
          </div>
          <div v-if="status.last_upgrade_result.log_path" class="text-xs text-neutral-500 mt-1">
            {{ t('updates.result_log') }}:
            <span class="font-mono break-all">{{ status.last_upgrade_result.log_path }}</span>
          </div>
          <div v-if="status.last_upgrade_result.backup_path" class="text-xs text-neutral-500">
            {{ t('updates.result_backup') }}:
            <span class="font-mono break-all">{{ status.last_upgrade_result.backup_path }}</span>
          </div>
        </div>
      </section>

      <!-- Všechna vydání od běžící verze po dostupnou; u aktuální instalace poznámky poslední verze. -->
      <section v-if="changes" class="rounded-lg border border-neutral-200 bg-surface p-5" data-testid="update-changes">
        <h2 class="text-lg font-semibold text-neutral-900">{{ t('updates.changes_title', { from: changes.from, to: changes.to }) }}</h2>
        <p class="mt-0.5 mb-3 text-sm text-neutral-500">{{ t('updates.changes_count', { count: changes.count }) }}</p>
        <div v-if="!changes.complete" class="mb-3 rounded-md border border-warning-200 bg-warning-50 p-3 text-sm text-warning-900" data-testid="update-changes-incomplete">
          {{ t('updates.changes_incomplete') }}
        </div>
        <ReleaseList :releases="changes.releases" />
      </section>
      <section v-else-if="status.release_notes_md" class="rounded-lg border border-neutral-200 bg-surface p-5">
        <h2 class="text-lg font-semibold text-neutral-900 mb-3">{{ t('updates.release_notes') }} (v{{ status.latest }})</h2>
        <ReleaseNotes :markdown="status.release_notes_md" />
      </section>

      <!-- How upgrade works — vždy viditelné, environment-specific instrukce -->
      <!--
        Ruční postup (docker-update.sh / nativní worker) je ve spravované
        instalaci návod k něčemu, co uživatel nemá jak spustit — proto se
        neukazuje vůbec.
      -->
      <section v-if="!isManaged" class="rounded-lg border border-neutral-200 bg-surface p-5">
        <h2 class="text-lg font-semibold text-neutral-900 mb-3">{{ t('updates.how_it_works') }}</h2>

        <template v-if="status.environment === 'docker'">
          <h3 class="text-sm font-semibold text-neutral-800 flex items-center gap-2 mt-1">
            <svg class="w-4 h-4 text-primary-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M20 7L9 18l-5-5"/></svg>
            {{ t('updates.how_docker_title') }}
          </h3>
          <p class="text-sm text-neutral-600 mt-1.5 leading-relaxed">{{ t('updates.how_docker_desc') }}</p>
          <p class="text-sm text-neutral-600 mt-3 leading-relaxed">{{ t('updates.how_docker_setup') }}</p>
          <pre class="mt-2 rounded-md bg-neutral-900 text-neutral-100 p-3 text-xs leading-relaxed overflow-x-auto"><code># Linux / macOS
cd /opt/myinvoice
bash cmd/docker-update.sh

# Windows (PowerShell)
cd C:\inetpub\myinvoice
powershell -NoProfile -ExecutionPolicy Bypass -File cmd\docker-update.ps1</code></pre>
        </template>

        <template v-else>
          <h3 class="text-sm font-semibold text-neutral-800 flex items-center gap-2 mt-1">
            <svg class="w-4 h-4 text-primary-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
            {{ t('updates.how_native_title') }}
          </h3>
          <p class="text-sm text-neutral-600 mt-1.5 leading-relaxed">{{ t('updates.how_native_desc') }}</p>

          <!-- Preflight: co brání automatické cestě -->
          <div v-if="preflight && !preflight.ok && preflight.supported"
            class="mt-3 rounded-md border border-warning-200 bg-warning-50 p-3">
            <div class="text-sm font-medium text-warning-900">{{ t('updates.preflight_blocked') }}</div>
            <ul class="mt-1.5 space-y-1">
              <li v-for="b in preflight.blockers" :key="b" class="text-sm text-warning-800 flex gap-1.5">
                <span aria-hidden="true">•</span><span>{{ b }}</span>
              </li>
            </ul>
          </div>
          <div v-else-if="preflight?.ok" class="mt-3 rounded-md border border-success-300 bg-success-50 p-3">
            <div class="text-sm font-medium text-success-800">{{ t('updates.preflight_ok') }}</div>
            <ul v-if="preflight.warnings.length" class="mt-1.5 space-y-1">
              <li v-for="w in preflight.warnings" :key="w" class="text-sm text-neutral-600 flex gap-1.5">
                <span aria-hidden="true">•</span><span>{{ w }}</span>
              </li>
            </ul>
          </div>

          <p class="text-sm text-neutral-600 mt-3 leading-relaxed">{{ t('updates.how_native_manual') }}</p>
          <pre class="mt-2 rounded-md bg-neutral-900 text-neutral-100 p-3 text-xs leading-relaxed overflow-x-auto"><code># Production bundle — nepotřebuje Composer ani Node
curl -LO https://github.com/radekhulan/myucto/releases/download/v{{ status.latest ?? 'X.Y.Z' }}/myucto-{{ status.latest ?? 'X.Y.Z' }}.tar.gz
curl -LO https://github.com/radekhulan/myucto/releases/download/v{{ status.latest ?? 'X.Y.Z' }}/myucto-{{ status.latest ?? 'X.Y.Z' }}.tar.gz.sha256
sha256sum -c myucto-{{ status.latest ?? 'X.Y.Z' }}.tar.gz.sha256
tar -xzf myucto-{{ status.latest ?? 'X.Y.Z' }}.tar.gz --strip-components=1 \
  --exclude='cfg.php' --exclude='cfg.local.php' --exclude='cfg.docker.php' \
  --exclude='storage' --exclude='private' --exclude='log'
php api/bin/migrate.php

# Nebo z gitu (vyžaduje Composer + Node + pnpm na hostu)
git fetch --tags
git checkout v{{ status.latest ?? 'X.Y.Z' }}
cd api && composer install --no-dev && cd ..
cd web && pnpm install && pnpm build && cd ..
php tools/generateManualHtml.php
php api/bin/migrate.php</code></pre>
        </template>

        <p class="text-xs text-neutral-500 mt-3">
          <a href="/manual?ch=102_Aktualizace" target="_blank" rel="noopener" class="text-primary-600 hover:text-primary-800 hover:underline">
            {{ t('updates.manual_link') }} →
          </a>
        </p>
      </section>
    </div>
    </LocalTabs>

    <div v-if="errorMsg" class="rounded-md bg-danger-50 border border-danger-500/40 p-4 text-sm text-danger-600">
      {{ errorMsg }}
    </div>
  </div>
</template>
