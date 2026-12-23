<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DimensionValue } from '@/api/dimensions'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6Capabilities, J6DecisionSchema, J6Draft, J6DraftEnvelope, J6SourceFilter } from '@/api/nonprofitTaxJ6Types'
import EmptyState from '@/components/ui/EmptyState.vue'
import FilterBar, { type FilterChip } from '@/components/ui/FilterBar.vue'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { formInput } from '@/components/ui/formStyles'
import { useToast } from '@/composables/useToast'
import J6GroupDecisionPanel from './J6GroupDecisionPanel.vue'
import { activityKindLabel, activityLabel, codeLabel, loadActivityKinds, money, regimeLabel, titleLabel } from './j6Labels'
import {
  emptyGroups, exceptionCount, GROUP_BRANCHES, groupBlock, groupSourceFilter, groupState, mergeGroupPage, ROW_ONLY_BRANCHES, topCounts,
  type J6GroupBlock, type J6GroupState, type J6MergedGroup, type J6MergedGroups,
} from './j6SourceGroups'

/**
 * Souhrn podkladu konceptu po skupinách (#402 bod 6): řádky se stejnou větví pravidel, účtem, činností, druhem činnosti
 * a režimem. Souhrn se načítá po částech (server přečte nejvýš 40 chunků snímku na volání) a části se sčítají podle
 * klíče. Skupinu bez výjimek jde rozhodnout jednou šablonou (J6GroupDecisionPanel); řádky výjimek a skupiny rozhodované
 * po řádku zůstávají v tabulce podkladu.
 */
const props = defineProps<{
  supplierId: number
  periodId: number
  draft: J6Draft
  capabilities: J6Capabilities | null
  schema: J6DecisionSchema | null
  editable: boolean
  busy: boolean
  /** Změna = koncept se změnil jinde (uložení, obnova): souhrn se načte znovu, během zápisu skupiny až po jeho konci. */
  reloadToken: number
  /** Důvody blokace, u kterých plocha nabízí nápravu (cíl je na ploše vidět). */
  resolvable?: readonly J6GroupBlock[]
  /** Obnova konceptu (náprava zastaralého snímku a pravidel) teď nejde; důvod ze serveru nebo null. */
  restoreDisabled?: boolean
  restoreReason?: string | null
  /** Založí na začátku zápisu hlášku pro případ, že uživatel mezitím odejde (událost by odpojený panel nepředal). */
  leaveReport?: () => (message: string) => void
}>()
const emit = defineEmits<{
  changed: [envelope: J6DraftEnvelope]
  failed: [error: unknown]
  running: [value: boolean]
  /** Panel skupiny je otevřený: plocha zatím nenačítá přehled, který by šablonu zahodil. */
  open: [value: boolean]
  'show-rows': [filter: J6SourceFilter]
  resolve: [block: J6GroupBlock]
  'declare-activity': []
}>()
const { t, te, locale } = useI18n()
const toast = useToast()

const BRANCHES = GROUP_BRANCHES
const merged = shallowRef<J6MergedGroups>(emptyGroups())
const loading = ref(false)
const parts = ref(0)
const failed = ref(false)
const activityKinds = ref<DimensionValue[]>([])
const filter = ref<{ account: string; branch: string; activity: string; open: boolean }>({ account: '', branch: '', activity: '', open: false })
/** Otevřená skupina: snímek z otevření, aby panel přežil nové načítání souhrnu (po dokončení se obnoví z nového souhrnu). */
const openGroup = shallowRef<J6MergedGroup | null>(null)
const running = ref(false)
let reloadPending = false
let ticket = 0

const block = computed(() => groupBlock(props.capabilities, props.editable, !!props.schema))
/** Důvod serveru u blokace `notAllowed`: přeložený kód chyby, jinak zpráva serveru. */
const blockReason = computed(() => {
  const action = props.capabilities?.actions?.group
  if (!action?.code) return ''
  return te('nonprofitTaxJ6.errors.' + action.code) ? t('nonprofitTaxJ6.errors.' + action.code) : action.message ?? ''
})
const RESOLVE_ICONS: Partial<Record<J6GroupBlock, string>> = {
  sourceStale: ICONS.uturn, rulesChanged: ICONS.uturn, sourceNotCaptured: ICONS.uturn, profileConflict: ICONS.uturn, sourceIncomplete: ICONS.eye, proposals: ICONS.clipboardCheck, noSchema: ICONS.edit,
}
/** Náprava blokace: obnova konceptu, zjištění, návrhy obnovy nebo postavení. Bez práva úprav není co napravit. */
const resolveAction = computed(() => {
  const value = block.value
  if (!value || !RESOLVE_ICONS[value] || !(props.resolvable ?? []).includes(value)) return null
  const restore = value === 'sourceStale' || value === 'rulesChanged' || value === 'sourceNotCaptured' || value === 'profileConflict'
  return { block: value, icon: RESOLVE_ICONS[value]!, disabled: restore && !!props.restoreDisabled, reason: restore ? props.restoreReason ?? null : null }
})
const groups = computed(() => [...merged.value.groups.values()].sort((a, b) => (a.account_code ?? '').localeCompare(b.account_code ?? '') || a.key.localeCompare(b.key)))
const accounts = computed(() => [...new Set(groups.value.map(group => group.account_code ?? String(group.account_id)))])
const activities = computed(() => [...new Set(groups.value.map(group => group.activity_kind_id).filter((id): id is number => id !== null))])
const visible = computed(() => groups.value.filter(group => (!filter.value.account || (group.account_code ?? String(group.account_id)) === filter.value.account)
  && (!filter.value.branch || group.branch === filter.value.branch)
  && (!filter.value.activity || String(group.activity_kind_id ?? '') === filter.value.activity)
  && (!filter.value.open || group.decided < group.rows)))
const chips = computed<FilterChip[]>(() => {
  const out: FilterChip[] = []
  if (filter.value.account) out.push({ key: 'account', label: t('nonprofitTaxJ6.source.account'), value: filter.value.account })
  if (filter.value.branch) out.push({ key: 'branch', label: t('nonprofitTaxJ6.groups.branch'), value: branchLabel(filter.value.branch) })
  if (filter.value.activity) out.push({ key: 'activity', label: t('nonprofitTaxJ6.source.activityKind'), value: activityName(Number(filter.value.activity)) })
  if (filter.value.open) out.push({ key: 'open', label: t('nonprofitTaxJ6.source.decided'), value: t('nonprofitTaxJ6.groups.onlyOpen') })
  return out
})

function branchLabel(branch: string): string {
  // Klíč překladu bez dvojtečky (`expense:zero` → `expense_zero`).
  const key = 'nonprofitTaxJ6.groups.branches.' + branch.replace(':', '_')
  return te(key) ? t(key) : branch
}
function activityName(id: number | null): string {
  if (id === null) return ''
  return activityKindLabel(t, activityKinds.value.find(kind => kind.id === id), id)
}
function groupLabel(group: J6MergedGroup): string {
  return [group.account_code ?? String(group.account_id), activityName(group.activity_kind_id)].filter(Boolean).join(' · ')
}
function axes(group: J6MergedGroup): string {
  return [activityName(group.activity_kind_id), activityLabel(t, te, group.activity), regimeLabel(t, te, group.tax_regime)].filter(Boolean).join(' · ')
}
function titlesText(group: J6MergedGroup): string {
  const { items, other } = topCounts(group.titles)
  const list = items.map(([code, count]) => `${titleLabel(t, te, code)} (${count})`)
  if (other) list.push(t('nonprofitTaxJ6.groups.otherCount', { count: other }))
  return list.join(', ')
}
function exceptionsText(group: J6MergedGroup): string {
  return Object.entries(group.exceptions).map(([reason, count]) => `${codeLabel(t, te, 'nonprofitTaxJ6.groups.exceptions', reason)} (${count})`).join(', ')
}
const STATE_CLASS: Record<J6GroupState, string> = {
  decided: 'bg-success-50 text-success-700',
  partial: 'bg-warning-50 text-warning-700',
  open: 'bg-neutral-100 text-neutral-700',
  rowOnly: 'bg-neutral-100 text-neutral-600',
}
/** Skupinu jde rozhodnout až po načtení celého souhrnu: počty z části souhrnu jsou jen dílčí. */
function canDecide(group: J6MergedGroup): boolean {
  return !block.value && !props.busy && !running.value && !loading.value && group.writable > 0
}
function declared(groups: J6MergedGroups, group: J6MergedGroup): string[] {
  return group.activity_kind_id === null ? [] : groups.declaredCohorts[String(group.activity_kind_id)] ?? []
}
/** Kohorty otevřené skupiny z úplného souhrnu; nové načtení souhrnu (po zápisu, po konfliktu) je do dočtení nemaže. */
const openCohorts = ref<string[]>([])
function openPanel(group: J6MergedGroup) {
  openGroup.value = group
  openCohorts.value = declared(merged.value, group)
}
function clearChip(key: string) {
  filter.value = { ...filter.value, [key]: key === 'open' ? false : '' }
}

/** Souhrn po částech; každá část se hned přičte, takže je vidět průběh. Novější načtení starší zahodí. */
async function load() {
  if (running.value) {
    reloadPending = true
    return
  }
  const current = ++ticket
  loading.value = true
  failed.value = false
  parts.value = 0
  const next = emptyGroups()
  merged.value = next
  try {
    let after: string | null = null
    do {
      const page = await nonprofitTaxJ6Api.sourceGroups(props.supplierId, props.periodId, props.draft.id, after)
      if (current !== ticket) return
      mergeGroupPage(next, page)
      merged.value = { groups: new Map(next.groups), declaredCohorts: { ...next.declaredCohorts } }
      parts.value++
      after = page.after !== after ? page.after : null
    } while (after)
    if (openGroup.value) {
      openGroup.value = next.groups.get(openGroup.value.key) ?? openGroup.value
      openCohorts.value = declared(next, openGroup.value)
    }
  } catch (value) {
    if (current !== ticket) return
    failed.value = true
    emit('failed', value)
  } finally {
    if (current === ticket) loading.value = false
  }
}
function setRunning(value: boolean) {
  running.value = value
  emit('running', value)
  if (!value && reloadPending) {
    reloadPending = false
    void load()
  }
}
function written(envelope: J6DraftEnvelope, complete: boolean, left = 0) {
  emit('changed', envelope)
  if (!complete) return
  openGroup.value = null
  // Zápis šablony skončil, ale skupina může mít řádky na rozhodnutí po řádku: hláška to řekne, ne „hotovo“.
  toast.success(left > 0 ? t('nonprofitTaxJ6.groups.writtenLeft', { count: left }) : t('nonprofitTaxJ6.groups.writtenAll'))
}
function declareActivity() {
  openGroup.value = null
  emit('declare-activity')
}
function showRows(group: J6MergedGroup) {
  emit('show-rows', groupSourceFilter(group))
}
watch(() => props.reloadToken, () => { void load() })
// Hned: „Doložit činnost“ souhrn odpojí dřív, než by se odložený watcher spustil.
watch(() => openGroup.value !== null, value => emit('open', value), { flush: 'sync' })
onBeforeUnmount(() => { if (openGroup.value) emit('open', false) })
onMounted(() => {
  void load()
  void loadActivityKinds().then(value => { activityKinds.value = value }).catch(() => undefined)
})
defineExpose({ reload: load })
</script>

<template>
  <section class="space-y-3" data-test="j6-source-groups">
    <div v-if="block" data-test="groups-blocked" role="status" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">
      <p>{{ block === 'notAllowed' ? t('nonprofitTaxJ6.groups.blocked.notAllowed', { reason: blockReason }) : t('nonprofitTaxJ6.groups.blocked.' + block) }}</p>
      <button v-if="resolveAction" type="button" data-test="groups-blocked-resolve" class="mt-2 w-full justify-center whitespace-nowrap sm:w-auto" :class="btnOutline('warning')"
        :disabled="resolveAction.disabled" @click="emit('resolve', resolveAction.block)">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="resolveAction.icon" /></svg>{{ t('nonprofitTaxJ6.groups.blockedAction.' + resolveAction.block) }}
      </button>
      <p v-if="resolveAction?.disabled && resolveAction.reason" data-test="groups-blocked-reason" class="mt-1 text-xs">{{ resolveAction.reason }}</p>
    </div>
    <FilterBar :active-count="chips.length" :chips="chips" @clear="clearChip" @clear-all="filter = { account: '', branch: '', activity: '', open: false }">
      <label class="flex flex-col text-xs text-neutral-600">{{ t('nonprofitTaxJ6.source.account') }}
        <select v-model="filter.account" data-test="groups-filter-account" :class="formInput" class="mt-1 h-9 min-w-[8rem]">
          <option value="">{{ t('nonprofitTaxJ6.source.all') }}</option>
          <option v-for="code in accounts" :key="code" :value="code">{{ code }}</option>
        </select>
      </label>
      <label class="flex flex-col text-xs text-neutral-600">{{ t('nonprofitTaxJ6.groups.branch') }}
        <select v-model="filter.branch" data-test="groups-filter-branch" :class="formInput" class="mt-1 h-9">
          <option value="">{{ t('nonprofitTaxJ6.source.all') }}</option>
          <option v-for="branch in BRANCHES" :key="branch" :value="branch">{{ branchLabel(branch) }}</option>
        </select>
      </label>
      <label v-if="activities.length" class="flex flex-col text-xs text-neutral-600">{{ t('nonprofitTaxJ6.source.activityKind') }}
        <select v-model="filter.activity" data-test="groups-filter-activity" :class="formInput" class="mt-1 h-9 min-w-[10rem]">
          <option value="">{{ t('nonprofitTaxJ6.source.all') }}</option>
          <option v-for="id in activities" :key="id" :value="String(id)">{{ activityName(id) }}</option>
        </select>
      </label>
      <label class="flex items-center gap-2 self-end pb-2 text-sm text-neutral-700">
        <input v-model="filter.open" type="checkbox" data-test="groups-filter-open" />{{ t('nonprofitTaxJ6.groups.onlyOpen') }}
      </label>
    </FilterBar>
    <p v-if="loading" role="status" data-test="groups-loading" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.groups.loading', { count: parts }) }}</p>
    <div v-if="failed" class="flex flex-wrap items-center gap-2 rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">
      <span class="min-w-0 flex-1">{{ t('nonprofitTaxJ6.groups.failed') }}</span>
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="groups-retry" :disabled="loading" @click="load">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitTaxJ6.tryAgain') }}
      </button>
    </div>

    <div class="space-y-2 md:hidden">
      <article v-for="group in visible" :key="'card:' + group.key" data-test="group-card" class="rounded-lg border border-neutral-200 bg-surface p-3 text-sm">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
          <strong>{{ group.account_code ?? group.account_id }} · {{ branchLabel(group.branch) }}</strong>
          <span class="font-mono whitespace-nowrap">{{ money(locale, group.amount_cents) }}</span>
        </div>
        <p v-if="axes(group)" class="text-xs text-neutral-600">{{ axes(group) }}</p>
        <p class="mt-1 flex flex-wrap items-center gap-2 text-xs">
          <span class="rounded-full px-2 py-0.5" :class="STATE_CLASS[groupState(group)]">{{ t('nonprofitTaxJ6.groups.states.' + groupState(group)) }}</span>
          <span>{{ t('nonprofitTaxJ6.groups.decidedOf', { decided: group.decided, rows: group.rows }) }}</span>
        </p>
        <p v-if="titlesText(group)" class="mt-1 text-xs text-neutral-600">{{ titlesText(group) }}</p>
        <p v-if="exceptionCount(group)" class="mt-1 text-xs text-warning-700">{{ exceptionsText(group) }}</p>
        <div class="mt-2 flex flex-wrap items-center gap-2">
          <button v-if="!ROW_ONLY_BRANCHES.has(group.branch)" type="button" class="whitespace-nowrap" :class="btnOutline('primary')" data-test="group-decide" :disabled="!canDecide(group)" @click="openPanel(group)">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.clipboardCheck" /></svg>{{ t('nonprofitTaxJ6.groups.decide') }}
          </button>
          <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="group-show-rows" @click="showRows(group)">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.eye" /></svg>{{ t('nonprofitTaxJ6.groups.showRows') }}
          </button>
        </div>
      </article>
      <EmptyState v-if="!visible.length && !loading" data-test="groups-empty" :variant="chips.length ? 'filtered' : 'empty'" :title="t(chips.length ? 'nonprofitTaxJ6.groups.noMatch' : 'nonprofitTaxJ6.empty')"
        :cta="chips.length ? t('common.empty_state.clear_filters') : undefined" dense boxed @action="filter = { account: '', branch: '', activity: '', open: false }" />
    </div>

    <div class="hidden md:block overflow-x-auto rounded-lg border border-neutral-200 bg-surface shadow-sm">
      <table class="w-full text-sm">
        <thead class="bg-neutral-50 text-xs uppercase tracking-wide text-neutral-500">
          <tr>
            <th class="px-3 py-2 text-left font-medium">{{ t('nonprofitTaxJ6.source.account') }}</th>
            <th class="px-3 py-2 text-left font-medium">{{ t('nonprofitTaxJ6.source.activityKind') }}</th>
            <th class="px-3 py-2 text-right font-medium">{{ t('nonprofitTaxJ6.groups.rowsColumn') }}</th>
            <th class="px-3 py-2 text-right font-medium">{{ t('nonprofitTaxJ6.sourceFindings.amount') }}</th>
            <th class="px-3 py-2 text-left font-medium">{{ t('nonprofitTaxJ6.source.state') }}</th>
            <th class="px-3 py-2 text-right font-medium"><span class="sr-only">{{ t('nonprofitTaxJ6.source.actions') }}</span></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-neutral-100">
          <tr v-for="group in visible" :key="group.key" data-test="group-row" class="align-top hover:bg-neutral-50">
            <td class="px-3 py-2">
              <div class="whitespace-nowrap">{{ group.account_code ?? group.account_id }}</div>
              <div class="text-xs text-neutral-500">{{ branchLabel(group.branch) }}</div>
            </td>
            <td class="px-3 py-2">
              <div>{{ activityName(group.activity_kind_id) || '—' }}</div>
              <div class="text-xs text-neutral-500">{{ [activityLabel(t, te, group.activity), regimeLabel(t, te, group.tax_regime)].filter(Boolean).join(' · ') || t('nonprofitTaxJ6.unknown') }}</div>
            </td>
            <td class="px-3 py-2 text-right whitespace-nowrap">{{ t('nonprofitTaxJ6.groups.decidedOf', { decided: group.decided, rows: group.rows }) }}</td>
            <td class="px-3 py-2 text-right font-mono whitespace-nowrap">{{ money(locale, group.amount_cents) }}</td>
            <td class="px-3 py-2">
              <span class="rounded-full px-2 py-0.5 text-xs" data-test="group-state" :class="STATE_CLASS[groupState(group)]">{{ t('nonprofitTaxJ6.groups.states.' + groupState(group)) }}</span>
              <div v-if="titlesText(group)" class="mt-1 text-xs text-neutral-600">{{ titlesText(group) }}</div>
              <div v-if="exceptionCount(group)" class="text-xs text-warning-700" data-test="group-exceptions">{{ exceptionsText(group) }}</div>
            </td>
            <td class="px-3 py-2 text-right">
              <div class="flex flex-col items-end gap-1">
                <button v-if="!ROW_ONLY_BRANCHES.has(group.branch)" type="button" class="whitespace-nowrap" :class="btnOutline('primary')" data-test="group-decide" :disabled="!canDecide(group)" @click="openPanel(group)">
                  <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.clipboardCheck" /></svg>{{ t('nonprofitTaxJ6.groups.decide') }}
                </button>
                <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="group-show-rows" @click="showRows(group)">
                  <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.eye" /></svg>{{ t('nonprofitTaxJ6.groups.showRows') }}
                </button>
              </div>
            </td>
          </tr>
          <EmptyState v-if="!visible.length && !loading" data-test="groups-empty" :colspan="6" :variant="chips.length ? 'filtered' : 'empty'" :title="t(chips.length ? 'nonprofitTaxJ6.groups.noMatch' : 'nonprofitTaxJ6.empty')"
            :cta="chips.length ? t('common.empty_state.clear_filters') : undefined" dense @action="filter = { account: '', branch: '', activity: '', open: false }" />
        </tbody>
      </table>
    </div>

    <J6GroupDecisionPanel v-if="openGroup" :key="openGroup.key" :supplier-id="supplierId" :period-id="periodId" :draft="draft" :schema="schema" :group="openGroup"
      :declared-cohorts="openCohorts" :label="groupLabel(openGroup)" :editable="editable && !block" :busy="busy && !running" :leave-report="leaveReport"
      @close="openGroup = null" @written="written" @changed="envelope => emit('changed', envelope)" @failed="value => emit('failed', value)" @running="setRunning" @declare-activity="declareActivity" />
  </section>
</template>
