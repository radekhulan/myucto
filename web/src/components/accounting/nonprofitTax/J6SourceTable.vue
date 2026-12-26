<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter, type RouteLocationRaw } from 'vue-router'
import { accountingApi, type ChartAccount } from '@/api/accounting'
import type { DimensionValue } from '@/api/dimensions'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6SourceFilter, J6SourceFinding, J6SourceRow } from '@/api/nonprofitTaxJ6Types'
import EmptyState from '@/components/ui/EmptyState.vue'
import FilterBar, { type FilterChip } from '@/components/ui/FilterBar.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { formInput } from '@/components/ui/formStyles'
import { journalEntryLink, journalSourceLink } from '@/utils/journalSourceLink'
import { activityKindLabel, activityLabel, dateLabel, loadActivityKinds, money, regimeLabel, titleLabel } from './j6Labels'
import { parseGroupKey } from './j6SourceGroups'
import { sameSourceFilter, sourceFilterFromQuery, sourceFilterToQuery, sourceViews, type J6SourceView } from './j6SourceView'

/**
 * Stránka podkladů konceptu nebo potvrzeného posouzení s kontextem dokladů podle současného deníku.
 * Filtry jdou na server přes celý snímek (stránka může být prázdná a přesto pokračovat) a u konceptu
 * se drží v URL. Ve výběru (kotva fondu, člen, vazba) nabízí místo posouzení volbu řádku.
 */
const props = withDefaults(defineProps<{
  supplierId: number
  periodId: number
  draftId?: number | null
  assessmentId?: number | null
  editable?: boolean
  /** Výběr řádku pro fond nebo vazbu: popis cíle a druh řádku, který cíl přijme (null = libovolný). */
  pick?: { label: string; kind: J6SourceRow['kind'] | null } | null
  /** false = filtr jen na místě (výběr řádku v jiném panelu nemá měnit filtr hlavní tabulky v URL). */
  urlSync?: boolean
  /** Konec období: nabídka účtů ve filtru podle účtového rozvrhu platného k tomuto datu, ne k dnešku. */
  asOf?: string | null
}>(), { draftId: null, assessmentId: null, editable: false, pick: null, urlSync: true, asOf: null })
const emit = defineEmits<{
  assess: [view: J6SourceView]
  pick: [view: J6SourceView]
  'cancel-pick': []
  failed: [error: unknown]
  rows: [views: J6SourceView[]]
}>()
const { t, te, locale } = useI18n()
/** Jazyk formátu částek a dat (hodnota, ne ref: šablona ho dostává jako argument). */
const lang = computed(() => locale.value)
const route = useRoute()
const router = useRouter()
// Tabulka žije ve stránce v KeepAlive: změny query jiné routy (proklik na doklad) se jí netýkají.
const routeName = route.name
const PAGE_LIMIT = 100
const KINDS: J6SourceRow['kind'][] = ['revenue', 'expense', 'receipt', 'fund_decrease']

const isDraft = computed(() => !!props.draftId)
// Filtr konceptu patří do URL (odkaz, návrat zpět); podklad historie a výběr řádku se filtrují jen na místě.
const syncUrl = computed(() => isDraft.value && props.urlSync !== false)
const views = ref<J6SourceView[]>([])
const findings = ref<J6SourceFinding[]>([])
const after = ref<string | null>(null)
const cursor = ref<string | null>(null)
const back = ref<(string | null)[]>([])
const loading = ref(false)
// Výběr řádku pro fond nebo vazbu začíná rovnou na druhu řádku, který cíl přijme.
const filter = ref<J6SourceFilter>(syncUrl.value ? sourceFilterFromQuery(route.query, true) : (props.pick?.kind ? { kind: props.pick.kind } : {}))
const accounts = ref<ChartAccount[]>([])
const activityKinds = ref<DimensionValue[]>([])
let ticket = 0

const accountCode = computed({
  get: () => accounts.value.find(account => account.id === filter.value.account_id)?.account_code ?? '',
  set: (code: string) => {
    const account = accounts.value.find(candidate => candidate.account_code === code)
    setFilter({ ...filter.value, account_id: account?.id })
  },
})
// Podklady J6 jsou výsledkové řádky (třídy 5 a 6) a fondy (účty 91x); řádek může nést i syntetický účet bez analytiky.
const accountChoices = computed(() => accounts.value.filter(account => /^(5|6|91)/.test(account.account_code))
  .sort((a, b) => a.account_code.localeCompare(b.account_code))
  .map(account => ({ value: account.account_code, label: `${account.account_code} ${account.name}` })))
/** Nabídka filtru: aktivní druhy a právě filtrovaný, i když je mezitím vyřazený. */
const activityChoices = computed(() => activityKinds.value.filter(kind => kind.is_active || kind.id === filter.value.activity_kind_id))
const chips = computed<FilterChip[]>(() => {
  const out: FilterChip[] = []
  const value = filter.value
  if (value.account_id) out.push({ key: 'account_id', label: t('nonprofitTaxJ6.source.account'), value: accountCode.value || String(value.account_id) })
  if (value.kind) out.push({ key: 'kind', label: t('nonprofitTaxJ6.source.kind'), value: t('nonprofitTaxJ6.source.kinds.' + value.kind) })
  if (value.activity_kind_id) {
    out.push({ key: 'activity_kind_id', label: t('nonprofitTaxJ6.source.activityKind'),
      value: activityKindLabel(t, activityKinds.value.find(kind => kind.id === value.activity_kind_id), value.activity_kind_id) })
  }
  if (value.decided) out.push({ key: 'decided', label: t('nonprofitTaxJ6.source.decided'), value: t('nonprofitTaxJ6.source.decidedValues.' + value.decided) })
  if (value.group) out.push({ key: 'group', label: t('nonprofitTaxJ6.groups.groupFilter'), value: groupChipValue(value.group) })
  return out
})

/** Skupina z „Zobrazit řádky“ souhrnu skupin: větev, kód účtu, druh činnosti, činnost a daňový režim místo surového klíče. */
function groupChipValue(key: string): string {
  const parsed = parseGroupKey(key)
  if (!parsed) return key
  const branch = 'nonprofitTaxJ6.groups.branches.' + parsed.branch.replace(':', '_')
  const account = accounts.value.find(item => item.id === parsed.account_id)?.account_code ?? String(parsed.account_id)
  const kind = parsed.activity_kind_id === null ? null
    : activityKindLabel(t, activityKinds.value.find(item => item.id === parsed.activity_kind_id), parsed.activity_kind_id)
  return [te(branch) ? t(branch) : parsed.branch, account, kind, activityLabel(t, te, parsed.activity), regimeLabel(t, te, parsed.tax_regime)].filter(Boolean).join(' · ')
}
function setFilter(next: J6SourceFilter) {
  const clean: J6SourceFilter = {}
  if (next.account_id) clean.account_id = next.account_id
  if (next.kind) clean.kind = next.kind
  if (next.activity_kind_id) clean.activity_kind_id = next.activity_kind_id
  if (next.decided && isDraft.value) clean.decided = next.decided
  if (next.group) clean.group = next.group
  if (sameSourceFilter(clean, filter.value)) return
  filter.value = clean
  if (syncUrl.value) void router.replace({ query: sourceFilterToQuery(route.query, clean) }).catch(() => {})
  restart()
}
function clearFilter(key: string) {
  setFilter({ ...filter.value, [key]: undefined })
}

/** Stránka a historie, na které tabulka míří; zobrazené (`cursor`, `back`) se jimi stanou až po úspěšném načtení. */
let target: { position: string | null; history: (string | null)[] } = { position: null, history: [] }
async function load(position: string | null, history: (string | null)[] = []) {
  target = { position, history }
  const current = ++ticket
  loading.value = true
  try {
    const page = props.draftId
      ? await nonprofitTaxJ6Api.draftSource(props.supplierId, props.periodId, props.draftId, position, PAGE_LIMIT, filter.value)
      : await nonprofitTaxJ6Api.assessmentSource(props.supplierId, props.periodId, props.assessmentId ?? 0, position, PAGE_LIMIT, filter.value)
    if (current !== ticket) return
    views.value = sourceViews(page)
    findings.value = page.findings
    after.value = page.after
    cursor.value = position
    back.value = history
    emit('rows', views.value)
  } catch (value) {
    if (current !== ticket) return
    // Zobrazená zůstává dřívější stránka i s historií: další načtení patří jí.
    target = { position: cursor.value, history: back.value }
    emit('failed', value)
  } finally {
    if (current === ticket) loading.value = false
  }
}
/** Jiný filtr: kurzory a historie dřívějšího k němu nepatří, ani když se první stránku nepodaří načíst. */
function restart() {
  cursor.value = null
  after.value = null
  back.value = []
  void load(null)
}
async function next() {
  if (!after.value) return
  await load(after.value, [...back.value, cursor.value])
}
/**
 * Znovu načte zobrazenou (nebo právě načítanou) stránku týmž kurzorem (po uložení rozhodnutí): kurzor podkladů konceptu je vázaný na snímek
 * podkladu, ne na revizi konceptu, takže uživatel zůstane na stejné stránce a uvidí nové rozhodnutí. Kurzor změněného
 * snímku server odmítne (`nonprofit_tax_cursor_stale`) a plocha nabídne obnovu jako u jiného zastarání.
 */
async function reload() {
  await load(target.position, target.history)
}
defineExpose({ reload })
async function previous() {
  if (back.value.length) await load(back.value.at(-1)!, back.value.slice(0, -1))
}

function documentLink(view: J6SourceView): { to: RouteLocationRaw; document: boolean } {
  const to = view.entry?.source_type ? journalSourceLink({ ...view.entry, source_type: view.entry.source_type }) : null
  return to ? { to, document: true } : { to: journalEntryLink(view.row.entry_id), document: false }
}
function rowFindings(view: J6SourceView): string[] {
  return findings.value.filter(item => item.line_id === view.row.line_id).map(item => item.code)
}
/** Zjištění, jehož řádek na stránce není (např. nejednoznačný zápis fondu mimo podklad); server ho posílá jednou. */
const pageFindings = computed(() => {
  const lines = new Set(views.value.map(view => view.row.line_id))
  return findings.value.filter(item => !lines.has(item.line_id))
})
function activityName(view: J6SourceView): string {
  return view.row.activity_kind_id === null ? '' : activityKindLabel(t, view.activityKind, view.row.activity_kind_id)
}
function pickable(view: J6SourceView): boolean {
  return !props.pick?.kind || view.row.kind === props.pick.kind
}
interface StateNote { text: string; tone: 'muted' | 'warning'; test?: string }
/** Poznámky ke stavu řádku (fondy, storna z dřívějška) – stejné v tabulce i v mobilní kartě. */
function stateNotes(view: J6SourceView): StateNote[] {
  const row = view.row
  const notes: StateNote[] = []
  if (row.kind === 'fund_decrease') notes.push({ text: t('nonprofitTaxJ6.fundDecreaseRow'), tone: 'muted', test: 'fund-decrease-row' })
  if (row.kind === 'receipt') notes.push({ text: t('nonprofitTaxJ6.fundReceiptRow'), tone: 'muted' })
  else if (row.fund_release) {
    notes.push({ text: row.fund_release.mode === 'capital' ? t('nonprofitTaxJ6.fundReleaseCapital', { line: row.fund_release.receipt_line_id })
      : t('nonprofitTaxJ6.fundReleaseManual', { line: row.fund_release.fund_line_id }), tone: 'muted', test: 'fund-release' })
  }
  if (row.prior_period_reversal || (row.fund_release?.mode === 'manual' && row.fund_release.prior_period_reversal)) {
    notes.push({ text: t('nonprofitTaxJ6.fundPriorPeriodReversal'), tone: 'warning' })
  }
  if (row.fund_release?.mode === 'capital' && row.fund_release.receipt_carried) {
    notes.push({ text: t('nonprofitTaxJ6.fundReleaseCarried'), tone: 'warning', test: 'fund-release-carried' })
  }
  return notes
}
function decisionText(view: J6SourceView): string {
  if (!view.decision) return t('nonprofitTaxJ6.source.notDecided')
  const regime = regimeLabel(t, te, view.decision.final_regime)
  return [titleLabel(t, te, view.decision.title), regime].filter(Boolean).join(' · ')
}
/** Prázdnou stránku způsobil filtr (a server už dál nehledá): nabídnout jeho zrušení. */
const emptyFiltered = computed(() => chips.value.length > 0 && !after.value)
const emptyText = computed(() => t(after.value ? 'nonprofitTaxJ6.source.continueSearch' : (chips.value.length ? 'nonprofitTaxJ6.source.noMatch' : 'nonprofitTaxJ6.empty')))

// Filtr z URL (zpět v prohlížeči, odkaz): převzít, jen když se liší od zobrazeného.
watch(() => route.query, (query) => {
  if (!syncUrl.value || route.name !== routeName) return
  const next = sourceFilterFromQuery(query, true)
  if (sameSourceFilter(next, filter.value)) return
  filter.value = next
  restart()
})
onMounted(() => {
  void load(null)
  // Číselníky jen pro výběry filtrů; jejich chyba stránku podkladů neblokuje.
  void accountingApi.listAccounts(props.asOf ? { asOf: props.asOf, supplierId: props.supplierId } : undefined)
    .then(value => { accounts.value = value }).catch(() => undefined)
  void loadActivityKinds().then(value => { activityKinds.value = value }).catch(() => undefined)
})
</script>

<template>
  <section class="space-y-3" data-test="j6-source-table">
    <div v-if="pick" data-test="source-pick" role="status" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-primary-200 bg-primary-50 p-3 text-sm text-primary-800">
      <span>{{ t('nonprofitTaxJ6.source.pickHint', { target: pick.label }) }}</span>
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="source-pick-cancel" @click="emit('cancel-pick')">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('nonprofitTaxJ6.cancel') }}
      </button>
    </div>
    <FilterBar :active-count="chips.length" :chips="chips" @clear="clearFilter" @clear-all="setFilter({})">
      <label class="flex flex-col text-xs text-neutral-600">{{ t('nonprofitTaxJ6.source.account') }}
        <SearchableSelect :model-value="accountCode || null" :options="accountChoices" data-test="source-filter-account" class="mt-1 min-w-[14rem]"
          :placeholder="t('nonprofitTaxJ6.source.all')" :aria-label="t('nonprofitTaxJ6.source.account')" :no-results-label="t('common.no_results')"
          :clear-label="t('nonprofitTaxJ6.clearChoice')" @update:model-value="value => { accountCode = value ?? '' }" />
      </label>
      <label class="flex flex-col text-xs text-neutral-600">{{ t('nonprofitTaxJ6.source.kind') }}
        <select :value="filter.kind ?? ''" data-test="source-filter-kind" :class="formInput" class="mt-1 h-9" @change="setFilter({ ...filter, kind: (($event.target as HTMLSelectElement).value || undefined) as J6SourceRow['kind'] | undefined })">
          <option value="">{{ t('nonprofitTaxJ6.source.all') }}</option>
          <option v-for="kind in KINDS" :key="kind" :value="kind">{{ t('nonprofitTaxJ6.source.kinds.' + kind) }}</option>
        </select>
      </label>
      <label v-if="activityChoices.length || filter.activity_kind_id" class="flex flex-col text-xs text-neutral-600">{{ t('nonprofitTaxJ6.source.activityKind') }}
        <select :value="filter.activity_kind_id ? String(filter.activity_kind_id) : ''" data-test="source-filter-activity" :class="formInput" class="mt-1 h-9 min-w-[10rem]" @change="setFilter({ ...filter, activity_kind_id: Number(($event.target as HTMLSelectElement).value) || undefined })">
          <option value="">{{ t('nonprofitTaxJ6.source.all') }}</option>
          <option v-for="kind in activityChoices" :key="kind.id" :value="String(kind.id)">{{ activityKindLabel(t, kind, kind.id) }}</option>
        </select>
      </label>
      <label v-if="isDraft" class="flex flex-col text-xs text-neutral-600">{{ t('nonprofitTaxJ6.source.decided') }}
        <select :value="filter.decided ?? ''" data-test="source-filter-decided" :class="formInput" class="mt-1 h-9" @change="setFilter({ ...filter, decided: (($event.target as HTMLSelectElement).value || undefined) as 'yes' | 'no' | undefined })">
          <option value="">{{ t('nonprofitTaxJ6.source.all') }}</option>
          <option value="no">{{ t('nonprofitTaxJ6.source.decidedValues.no') }}</option>
          <option value="yes">{{ t('nonprofitTaxJ6.source.decidedValues.yes') }}</option>
        </select>
      </label>
    </FilterBar>
    <p class="text-xs text-neutral-500">{{ t('nonprofitTaxJ6.source.liveContext') }}</p>
    <ul v-if="pageFindings.length" data-test="source-page-findings" class="space-y-1 rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">
      <li v-for="item in pageFindings" :key="item.line_id + ':' + item.code">{{ t('nonprofitTax.findings.' + item.code) }} · {{ t('nonprofitTaxJ6.source.lineLabel', { line: item.line_id }) }}</li>
    </ul>

    <div class="space-y-2 md:hidden">
      <article v-for="view in views" :key="'card:' + view.row.id" data-test="source-card" class="rounded-lg border border-neutral-200 bg-surface p-3 text-sm">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
          <strong>{{ view.entry?.document_no || (view.entry ? '—' : t('nonprofitTaxJ6.source.entryMissing')) }}</strong>
          <span class="font-mono whitespace-nowrap">{{ money(lang, view.row.amount_cents) }}</span>
        </div>
        <p class="text-xs text-neutral-600">{{ dateLabel(lang, view.row.date) }} · {{ view.row.account_code }} · {{ t('nonprofitTaxJ6.source.kinds.' + view.row.kind) }}</p>
        <p v-if="view.entry?.description || view.entry?.partner" class="text-xs text-neutral-600">{{ [view.entry?.description, view.entry?.partner].filter(Boolean).join(' · ') }}</p>
        <p v-if="activityName(view) || view.row.tax_regime" class="text-xs text-neutral-600">{{ [activityName(view), regimeLabel(t, te, view.row.tax_regime)].filter(Boolean).join(' · ') }}</p>
        <p v-for="code in rowFindings(view)" :key="code" class="mt-1 text-xs text-warning-700">{{ t('nonprofitTax.findings.' + code) }}</p>
        <p v-for="note in stateNotes(view)" :key="note.text" :data-test="note.test" class="mt-1 text-xs" :class="note.tone === 'warning' ? 'text-warning-700' : 'text-neutral-500'">{{ note.text }}</p>
        <p v-if="view.decision !== undefined" class="mt-1 text-xs" :class="view.decision ? 'text-success-700' : 'text-neutral-500'">{{ decisionText(view) }}</p>
        <div class="mt-2 flex flex-wrap items-center gap-2">
          <button v-if="pick" type="button" class="whitespace-nowrap" :class="btnOutline('primary')" data-test="source-pick-row" :disabled="!pickable(view)" @click="emit('pick', view)">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.source.pick') }}
          </button>
          <button v-else-if="isDraft" type="button" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="!editable" @click="emit('assess', view)">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.edit" /></svg>{{ t('nonprofitTaxJ6.assess') }}
          </button>
          <RouterLink :to="documentLink(view).to" class="text-xs font-medium text-primary-600 hover:underline whitespace-nowrap">
            {{ documentLink(view).document ? t('nonprofitTaxJ6.sourceFindings.openDocument') : t('nonprofitTaxJ6.sourceFindings.openEntry') }} →
          </RouterLink>
        </div>
      </article>
      <EmptyState v-if="!views.length && !loading" data-test="source-empty" :variant="emptyFiltered ? 'filtered' : 'empty'" :icon="after ? 'search' : undefined" :title="emptyText"
        :cta="emptyFiltered ? t('common.empty_state.clear_filters') : undefined" dense boxed @action="setFilter({})" />
    </div>

    <div class="hidden md:block overflow-x-auto rounded-lg border border-neutral-200 bg-surface shadow-sm">
      <table class="w-full text-sm">
        <thead class="bg-neutral-50 text-xs uppercase tracking-wide text-neutral-500">
          <tr>
            <th class="px-3 py-2 text-left font-medium">{{ t('nonprofitTaxJ6.sourceFindings.date') }}</th>
            <th class="px-3 py-2 text-left font-medium">{{ t('nonprofitTaxJ6.sourceFindings.document') }}</th>
            <th class="px-3 py-2 text-left font-medium">{{ t('nonprofitTaxJ6.source.account') }}</th>
            <th class="px-3 py-2 text-left font-medium">{{ t('nonprofitTaxJ6.source.activityKind') }}</th>
            <th class="px-3 py-2 text-right font-medium">{{ t('nonprofitTaxJ6.sourceFindings.amount') }}</th>
            <th class="px-3 py-2 text-left font-medium">{{ t('nonprofitTaxJ6.source.state') }}</th>
            <th class="px-3 py-2 text-right font-medium"><span class="sr-only">{{ t('nonprofitTaxJ6.source.actions') }}</span></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-neutral-100">
          <tr v-for="view in views" :key="view.row.id" data-test="source-row" class="align-top hover:bg-neutral-50">
            <td class="px-3 py-2 whitespace-nowrap">{{ dateLabel(lang, view.row.date) }}</td>
            <td class="px-3 py-2">
              <div>{{ view.entry?.document_no || (view.entry ? '—' : t('nonprofitTaxJ6.source.entryMissing')) }}</div>
              <div v-if="view.entry?.description" class="text-xs text-neutral-500">{{ view.entry.description }}</div>
              <div v-if="view.entry?.partner" class="text-xs text-neutral-500">{{ view.entry.partner }}</div>
            </td>
            <td class="px-3 py-2">
              <div class="whitespace-nowrap">{{ view.row.account_code }}</div>
              <div class="text-xs text-neutral-500">{{ t('nonprofitTaxJ6.source.kinds.' + view.row.kind) }}</div>
            </td>
            <td class="px-3 py-2">
              <div>{{ activityName(view) || '—' }}</div>
              <div class="text-xs text-neutral-500">{{ regimeLabel(t, te, view.row.tax_regime) || t('nonprofitTaxJ6.unknown') }}</div>
            </td>
            <td class="px-3 py-2 text-right font-mono whitespace-nowrap">{{ money(lang, view.row.amount_cents) }}</td>
            <td class="px-3 py-2">
              <div v-if="view.decision !== undefined" class="text-xs" :class="view.decision ? 'text-success-700' : 'text-neutral-500'" data-test="source-decision">{{ decisionText(view) }}</div>
              <div v-for="code in rowFindings(view)" :key="code" class="text-xs text-warning-700">{{ t('nonprofitTax.findings.' + code) }}</div>
              <div v-for="note in stateNotes(view)" :key="note.text" :data-test="note.test" class="text-xs" :class="note.tone === 'warning' ? 'text-warning-700' : 'text-neutral-500'">{{ note.text }}</div>
            </td>
            <td class="px-3 py-2 text-right">
              <div class="flex flex-col items-end gap-1">
                <button v-if="pick" type="button" class="whitespace-nowrap" :class="btnOutline('primary')" data-test="source-pick-row" :disabled="!pickable(view)" @click="emit('pick', view)">
                  <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.source.pick') }}
                </button>
                <button v-else-if="isDraft" type="button" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="!editable" @click="emit('assess', view)">
                  <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.edit" /></svg>{{ t('nonprofitTaxJ6.assess') }}
                </button>
                <RouterLink :to="documentLink(view).to" data-test="source-document-link" class="text-xs font-medium text-primary-600 hover:underline whitespace-nowrap">
                  {{ documentLink(view).document ? t('nonprofitTaxJ6.sourceFindings.openDocument') : t('nonprofitTaxJ6.sourceFindings.openEntry') }} →
                </RouterLink>
              </div>
            </td>
          </tr>
          <EmptyState v-if="!views.length && !loading" data-test="source-empty" :colspan="7" :variant="emptyFiltered ? 'filtered' : 'empty'" :icon="after ? 'search' : undefined" :title="emptyText"
            :cta="emptyFiltered ? t('common.empty_state.clear_filters') : undefined" dense @action="setFilter({})" />
        </tbody>
      </table>
    </div>
    <div class="flex flex-wrap gap-2">
      <button type="button" data-test="source-previous" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading || !back.length" @click="previous"><svg class="h-4 w-4 shrink-0 rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.previous') }}</button>
      <button type="button" data-test="source-next" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading || !after" @click="next"><svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}</button>
    </div>
  </section>
</template>
