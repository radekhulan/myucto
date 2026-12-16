<script setup lang="ts">
import { computed, ref, onMounted, onBeforeUnmount, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { crmApi, type ActionItem, type ActionItemsResult } from '@/api/crm'
import { apiErrorMessage } from '@/api/errors'
import { ensureInstanceStatus, instanceStatus } from '@/api/instanceStatus'
import { resolveHostingActions, type HostingActionSeverity } from '@/api/hostingActions'
import { PWA_INSTALL_ITEM_TYPE, usePwaInstall } from '@/composables/usePwaInstall'

import { unreadCompanyMessagesPath } from '@/api/companyMessages'
import { companyMessageWorkloadPath, fetchCompanyMessageWorkload } from '@/api/companyMessageWorkload'
import { useSupplierStore } from '@/stores/supplier'
import { usePaneActivity } from '@/workspace/paneActivity'
import { useWindowRefresh } from '@/composables/useWindowRefresh'

const props = defineProps<{
  messagesOnly?: boolean
  providedData?: ActionItemsResult
  reloadData?: () => Promise<ActionItemsResult>
}>()
const { t } = useI18n()
const auth = useAuthStore()
const toast = useToast()
const supplier = useSupplierStore()
const paneActive = usePaneActivity()
const messageWorkload = ref({ unread_topics: 0, action_required: 0, overdue: 0 })
let workloadRevision = 0

async function loadMessageWorkload() {
  const revision = ++workloadRevision
  if (!auth.canRead('documents.messages')) return
  try {
    const result = await fetchCompanyMessageWorkload()
    if (revision === workloadRevision) messageWorkload.value = result
  } catch {
    // Ostatní akce se načítají nezávisle.
  }
}

function refreshMessageWorkload() {
  if (paneActive.value && !document.hidden) void loadMessageWorkload()
}

watch([() => supplier.currentSupplierId, () => auth.canRead('documents.messages')], () => {
  messageWorkload.value = { unread_topics: 0, action_required: 0, overdue: 0 }
  void loadMessageWorkload()
}, { immediate: true })
watch(paneActive, active => { if (active) refreshMessageWorkload() })
useWindowRefresh(loadMessageWorkload, () => auth.canRead('documents.messages'), { partial: true })

let workloadTimer: number | undefined
onMounted(() => {
  workloadTimer = window.setInterval(refreshMessageWorkload, 15000)
  document.addEventListener('visibilitychange', refreshMessageWorkload)
})
onBeforeUnmount(() => {
  ++workloadRevision
  window.clearInterval(workloadTimer)
  document.removeEventListener('visibilitychange', refreshMessageWorkload)
})

const actionItems = ref<ActionItemsResult | null>(null)
const openMenuType = ref<string | null>(null)

/**
 * Provoz instalace — nahoře a barevně.
 *
 * Proč mimo seznam ze serveru: tyhle položky nejsou úkoly z účetnictví, které
 * si jde odložit na příště. Neuhrazená platba a zaplněný disk jsou stavy, které
 * uživateli něco ZAVÍRAJÍ, takže se nedají odkliknout ani odložit — a musí být
 * první, protože když nejde zaplatit, je jedno, kolik faktur čeká na zaúčtování.
 *
 * ⚠️ Na self-hosted instalaci je seznam prázdný a nevykreslí se ani řádek;
 * `instanceStatus` tam nic nenačte (viz `ensureInstanceStatus`).
 */
const hostingItems = computed(() => props.messagesOnly ? [] : resolveHostingActions(instanceStatus.status.value))

watch(
  () => [props.messagesOnly, auth.isManagedInstallation, auth.isSuperadmin] as const,
  ([messagesOnly, managed, superadmin]) => { if (!messagesOnly) void ensureInstanceStatus({ managed, superadmin }) },
  { immediate: true },
)

/** Barvy podle závažnosti. `info` je oznámení, ne poplach — proto brand, ne jantar. */
const HOSTING_TONE: Record<HostingActionSeverity, { row: string; dot: string; title: string }> = {
  high:   { row: 'bg-danger-50 border-l-4 border-danger-500',      dot: 'bg-danger-500',  title: 'text-danger-600' },
  medium: { row: 'bg-warning-50 border-l-4 border-warning-500',    dot: 'bg-warning-500', title: 'text-warning-600' },
  info:   { row: 'bg-primary-50/60 border-l-4 border-primary-400', dot: 'bg-primary-400', title: 'text-primary-800' },
}

/** Termín se formátuje až tady; `null` znamená, že v textu žádný nebude. */
function hostingHint(item: { hintKey: string; at: number | null; percent: number | null; quotaGb: number | null; active: number | null; limit: number | null }): string {
  return t(item.hintKey, {
    date: item.at === null ? '' : new Date(item.at * 1000).toLocaleDateString(),
    percent: item.percent === null ? '' : new Intl.NumberFormat(undefined, { maximumFractionDigits: 1 }).format(item.percent),
    gb: item.quotaGb ?? '',
    active: item.active ?? '',
    limit: item.limit ?? '',
  })
}

/**
 * Instalace na plochu je klientská položka: server o ní neví, jen drží její odložení
 * (`dismissed_types`). Nabízí se všude mimo nainstalovanou aplikaci a skrývá se rovnou
 * napořád; viz `usePwaInstall`.
 */
const pwa = usePwaInstall()
const pwaItem = computed<ActionItem | null>(() => {
  if (!actionItems.value || !auth.canWrite('dashboard') || !pwa.mode.value) return null
  if (actionItems.value.dismissed_types?.includes(PWA_INSTALL_ITEM_TYPE)) return null
  return { type: PWA_INSTALL_ITEM_TYPE, severity: 'low', title: '', hint: '', link: '', dismissible: true }
})
const messageItems = computed<ActionItem[]>(() => {
  const { unread_topics, action_required, overdue } = messageWorkload.value
  const items: ActionItem[] = []
  if (overdue > 0) items.push({
    type: 'company_message_overdue',
    severity: 'high',
    title: t('company_messages.overdue_title'),
    hint: t('company_messages.overdue_count', overdue),
    link: companyMessageWorkloadPath('overdue'),
    dismissible: false,
  })
  if (unread_topics > 0) items.push({
    type: 'company_messages',
    severity: 'medium',
    title: t('company_messages.unread_title'),
    hint: t('company_messages.unread_count', unread_topics),
    link: unreadCompanyMessagesPath,
    dismissible: false,
  })
  if (action_required > 0) items.push({
    type: 'company_message_workload',
    severity: 'medium',
    title: t('company_messages.workload.action_required'),
    hint: t('company_messages.workload.action_count', action_required),
    link: companyMessageWorkloadPath('action_required'),
    dismissible: false,
  })
  return items
})
const displayItems = computed<ActionItem[]>(() => [
  ...messageItems.value,
  ...(props.messagesOnly ? [] : (actionItems.value?.items ?? [])),
  ...(!props.messagesOnly && pwaItem.value ? [pwaItem.value] : []),
])

async function installPwa() {
  if (await pwa.install()) toast.success(t('crm.action_items.pwa_install_done'))
}

/** Kolik toho celkem čeká — hostingové položky se počítají taky. */
const totalCount = computed(() => messageItems.value.length
  + (props.messagesOnly ? 0 : (actionItems.value?.total ?? 0) + hostingItems.value.length + (pwaItem.value ? 1 : 0)))

function toggleMenu(type: string) {
  openMenuType.value = openMenuType.value === type ? null : type
}

async function dismissItem(itemType: string, mode: 'day' | 'week' | 'forever' | 'historical') {
  try {
    await crmApi.dismissActionItem(itemType, mode)
    openMenuType.value = null
    await reload()
    toast.success(t('crm.action_items.dismissed'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

async function restoreAllDismissed() {
  try {
    const r = await crmApi.restoreAllActionItems()
    await reload()
    toast.success(t('crm.action_items.restored_n', { n: r.restored }))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

/**
 * Doplatek DPPO se dotahuje ZVLÁŠŤ. Je to živá projekce celoročního účetnictví
 * (naměřeno 444 z 473 ms původního feedu), takže kdyby byl součástí action-items,
 * čekal by dashboard půl vteřiny na jednu dlaždici. Takhle se seznam vykreslí hned
 * a daňová položka do něj přibude, až dopočítá.
 *
 * Selhání je tiché a bez následků — zbytek seznamu je už zobrazený.
 */
async function loadTaxBalance() {
  const feed = actionItems.value
  try {
    const r = await crmApi.actionItemTaxBalance()
    if (r.item && feed && actionItems.value === feed) {
      appendItem(r.item)
    }
  } catch {
    // dlaždice se prostě neobjeví
  }
}

function appendItem(item: ActionItem) {
  if (!actionItems.value) return
  // Ochrana proti dvojímu vložení (dismiss/restore znovu načte seznam i dlaždici).
  if (actionItems.value.items.some(i => i.type === item.type)) return
  actionItems.value.items.push(item)
  actionItems.value.total += 1
}

async function reload() {
  if (props.reloadData) { await props.reloadData(); return }
  actionItems.value = await crmApi.actionItems()
  await loadTaxBalance()
}

watch([() => props.messagesOnly, () => props.providedData], async ([messagesOnly, data], _, onCleanup) => {
  actionItems.value = null
  if (messagesOnly) return
  let current = true
  onCleanup(() => { current = false })
  try {
    if (data) {
      // Lokální doplatek DPPO nesmí měnit položky z dávkové odpovědi editoru.
      actionItems.value = { ...data, items: data.items.map(item => ({ ...item })) }
    } else {
      const result = await (props.reloadData ? props.reloadData() : crmApi.actionItems())
      if (!current) return
      actionItems.value = result
    }
    void loadTaxBalance()
  } catch {
    // Oznámení o zprávách funguje i při chybě načtení úkolů.
  }
}, { immediate: true })
</script>

<template>
  <!-- ═══ Action items widget (daily TODO) ═══ -->
  <!-- Nejcennější widget na dashboardu (co mám dneska udělat) měl doteď vzhled
       nejtišší karty. Zvednutá plocha + brand rámeček mu dávají váhu, kterou
       jeho obsah zaslouží. `to-white` bylo navíc v dark módu doslova bílé —
       gradient musí končit v tokenu plochy, ne v natvrdo zapsané barvě. -->
  <!-- Pozor: kontejner NESMÍ mít `overflow-hidden`. Nabídka odložení je `absolute`
       uvnitř řádku, takže u posledního řádku přesahuje pod kartu a `overflow-hidden`
       ji uřízne. Zaoblení proto drží přímo hlavička a poslední řádek. -->
  <div v-if="totalCount > 0" class="bg-surface-raised border border-primary-500/25 rounded-xl shadow-md">
    <header class="px-5 py-3.5 border-b border-neutral-200 flex items-center justify-between gap-3 bg-gradient-to-r from-primary-50 to-surface rounded-t-xl">
      <h3 class="flex items-center gap-2 text-[13px] font-semibold uppercase tracking-[0.12em] text-primary-700">
        <span aria-hidden="true">⚡</span>
        {{ t('crm.action_items.title') }}
        <span class="inline-flex items-center justify-center min-w-5 h-5 px-1.5 bg-primary-600 text-white rounded-full text-xs font-semibold tabular-nums">{{ totalCount }}</span>
      </h3>
      <button v-if="!messagesOnly && actionItems && actionItems.dismissed_count > 0 && auth.canWrite('dashboard')" type="button" @click="restoreAllDismissed"
        class="text-xs text-neutral-500 hover:text-primary-600 underline decoration-dotted">
        {{ t('crm.action_items.restore_n', { n: actionItems.dismissed_count }) }}
      </button>
    </header>
    <div class="divide-y divide-neutral-100">
      <!-- ═══ Provoz instalace — vždy první a barevně ═══
           ⚠️ Bez nabídky odložení: neuhrazená platba ani plný disk nejsou úkol,
           který jde odsunout na příště, a zaváděné rozšíření není výzva k nákupu. -->
      <RouterLink
        v-for="hosting in hostingItems" :key="hosting.kind"
        :to="hosting.link"
        class="flex items-center gap-3 px-5 py-3 hover:brightness-[0.98]"
        :class="HOSTING_TONE[hosting.severity].row"
        :data-hosting-action="hosting.kind"
      >
        <span class="inline-block w-2.5 h-2.5 rounded-full shrink-0" :class="HOSTING_TONE[hosting.severity].dot"></span>
        <div class="min-w-0 flex-1">
          <div class="text-sm font-semibold" :class="HOSTING_TONE[hosting.severity].title">{{ t(hosting.titleKey) }}</div>
          <div class="text-xs text-neutral-600 mt-0.5">{{ hostingHint(hosting) }}</div>
        </div>
        <svg class="w-4 h-4 shrink-0 text-neutral-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
      </RouterLink>

      <div v-for="item in displayItems" :key="item.type"
        class="relative px-5 py-3 last:rounded-b-xl"
        :class="item.type === PWA_INSTALL_ITEM_TYPE ? 'bg-primary-50/60 hover:bg-primary-50' : 'hover:bg-neutral-50'">
        <div class="flex items-center justify-between">
        <!-- Instalace na plochu: vlastní řádek bez odkazu, na Androidu s tlačítkem, na iOS s návodem -->
        <div v-if="item.type === PWA_INSTALL_ITEM_TYPE" class="flex items-center gap-3 flex-1 min-w-0 flex-wrap" data-pwa-install>
          <span class="-ml-1.5 inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-primary-100 text-primary-700" aria-hidden="true">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><rect x="6" y="2.5" width="12" height="19" rx="2.5"/><path stroke-linecap="round" stroke-linejoin="round" d="M12 7.5v6m0 0-2.5-2.5M12 13.5l2.5-2.5M10.5 18.5h3"/></svg>
          </span>
          <div class="min-w-0 flex-1">
            <div class="text-sm font-medium text-primary-800">{{ t('crm.action_items.pwa_install_title') }}</div>
            <div v-if="pwa.mode.value === 'ios'" class="text-xs text-neutral-500 mt-0.5">
              {{ t('crm.action_items.pwa_install_ios_before') }}
              <svg class="inline-block w-4 h-4 align-text-bottom" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v12M8 7l4-4 4 4M6 11H5a1 1 0 0 0-1 1v8a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-8a1 1 0 0 0-1-1h-1"/></svg>
              {{ t('crm.action_items.pwa_install_ios_after') }}
            </div>
            <div v-else-if="pwa.mode.value === 'manual'" class="text-xs text-neutral-500 mt-0.5">{{ t('crm.action_items.pwa_install_manual') }}</div>
            <div v-else class="text-xs text-neutral-500 mt-0.5">{{ t('crm.action_items.pwa_install_hint') }}</div>
          </div>
          <button v-if="pwa.mode.value === 'prompt'" type="button" @click="installPwa"
            class="inline-flex items-center gap-1.5 whitespace-nowrap px-3 py-1.5 rounded-md bg-primary-600 hover:bg-primary-700 text-white text-sm font-medium">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3M12 4v12m0 0l-4-4m4 4l4-4"/></svg>
            {{ t('crm.action_items.pwa_install_button') }}
          </button>
        </div>
        <RouterLink v-else :to="item.link" class="flex items-center gap-3 flex-1 min-w-0">
          <span :class="['inline-block w-2.5 h-2.5 rounded-full shrink-0',
            item.severity === 'high' ? 'bg-danger-500' :
            item.severity === 'medium' ? 'bg-warning-500' : 'bg-neutral-400']"></span>
          <div class="min-w-0">
            <div class="text-sm font-medium text-neutral-700">{{ item.title_key ? t(item.title_key, { account: item.title }) : item.title }}</div>
            <div class="text-xs text-neutral-500 mt-0.5">{{ item.hint_key ? t(item.hint_key) : item.hint }}</div>
          </div>
        </RouterLink>
        <div class="flex items-center gap-1 ml-3 shrink-0">
          <RouterLink v-if="item.type !== PWA_INSTALL_ITEM_TYPE" :to="item.link" class="text-neutral-400 hover:text-primary-700 p-1 transition-transform hover:translate-x-0.5" :title="t('crm.action_items.go_to')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
          </RouterLink>
          <button v-if="item.type === 'eet_off_deadline' && auth.canWrite('dashboard')" type="button" data-test="action-item-not-relevant"
            @click.stop="dismissItem(item.type, 'forever')"
            class="text-xs text-neutral-500 hover:text-neutral-800 px-2 py-1 rounded hover:bg-neutral-100 whitespace-nowrap">
            {{ t('crm.action_items.not_relevant') }}
          </button>
          <button v-if="item.type === PWA_INSTALL_ITEM_TYPE" type="button" @click.stop="dismissItem(item.type, 'forever')"
            class="text-neutral-400 hover:text-neutral-700 p-1 rounded hover:bg-neutral-100"
            :title="t('crm.action_items.pwa_install_hide')" :aria-label="t('crm.action_items.pwa_install_hide')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
          </button>
          <button v-else-if="item.dismissible !== false && auth.canWrite('dashboard')" type="button" @click.stop="toggleMenu(item.type)"
            class="text-neutral-400 hover:text-neutral-700 p-1 rounded hover:bg-neutral-100"
            :title="t('crm.action_items.dismiss')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 5v.01M12 12v.01M12 19v.01M12 6a1 1 0 1 1 0-2 1 1 0 0 1 0 2zm0 7a1 1 0 1 1 0-2 1 1 0 0 1 0 2zm0 7a1 1 0 1 1 0-2 1 1 0 0 1 0 2z"/></svg>
          </button>
          <div v-if="(openMenuType === item.type) && auth.canWrite('dashboard')"
            class="absolute right-3 top-12 z-20 bg-surface border border-neutral-200 rounded-md shadow-lg py-1 w-[280px]"
            @click.stop>
            <div class="px-3 py-1.5 text-xs uppercase tracking-wide text-neutral-500 font-semibold border-b border-neutral-100">
              {{ t('crm.action_items.dismiss_title') }}
            </div>
            <button type="button" @click="dismissItem(item.type, 'day')"
              class="w-full text-left px-3 py-2 text-sm hover:bg-neutral-50 text-neutral-700">
              {{ t('crm.action_items.dismiss_day') }}
              <div class="text-xs text-neutral-400">{{ t('crm.action_items.dismiss_day_hint') }}</div>
            </button>
            <button type="button" @click="dismissItem(item.type, 'week')"
              class="w-full text-left px-3 py-2 text-sm hover:bg-neutral-50 text-neutral-700">
              {{ t('crm.action_items.dismiss_week') }}
              <div class="text-xs text-neutral-400">{{ t('crm.action_items.dismiss_week_hint') }}</div>
            </button>
            <button type="button" @click="dismissItem(item.type, 'historical')"
              class="w-full text-left px-3 py-2 text-sm hover:bg-neutral-50 text-neutral-700">
              {{ t('crm.action_items.dismiss_historical') }}
              <div class="text-xs text-neutral-400">{{ t('crm.action_items.dismiss_historical_hint') }}</div>
            </button>
            <button type="button" @click="dismissItem(item.type, 'forever')"
              class="w-full text-left px-3 py-2 text-sm hover:bg-neutral-50 text-danger-600 border-t border-neutral-100">
              {{ t('crm.action_items.dismiss_forever') }}
              <div class="text-xs text-neutral-400">{{ t('crm.action_items.dismiss_forever_hint') }}</div>
            </button>
          </div>
        </div>
        </div>
        <!-- Rozpad (FV / PF / banka) — jen u položek s breakdown (unbooked_documents) -->
        <div v-if="item.breakdown && item.breakdown.length"
          class="flex flex-wrap gap-2 mt-2 ml-[1.375rem]">
          <RouterLink v-for="b in item.breakdown" :key="b.key" :to="b.link"
            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-neutral-100 hover:bg-primary-50 text-xs text-neutral-600 hover:text-primary-700 whitespace-nowrap">
            <span>{{ t('crm.action_items.breakdown_' + b.key) }}</span>
            <!-- Bez počtu jde o nabídku cesty (průvodce), ne o rozpad čísla — „0" by tam lhala. -->
            <span v-if="b.count !== undefined && b.count !== null" class="font-semibold">{{ b.count }}</span>
          </RouterLink>
        </div>
      </div>
    </div>
  </div>

  <!-- ═══ Standalone restore hint — pro případ že total=0 ale jsou skryté ═══ -->
  <div v-else-if="actionItems && actionItems.dismissed_count > 0"
    class="bg-neutral-50 border border-neutral-200 rounded-lg px-4 py-2 flex items-center justify-between text-sm">
    <span class="text-neutral-500">
      {{ t('crm.action_items.all_clear_n_hidden', { n: actionItems.dismissed_count }) }}
    </span>
    <button v-if="auth.canWrite('dashboard')" type="button" @click="restoreAllDismissed"
      class="text-xs text-primary-600 hover:text-primary-700 underline decoration-dotted">
      {{ t('crm.action_items.restore_n', { n: actionItems.dismissed_count }) }}
    </button>
  </div>
</template>
