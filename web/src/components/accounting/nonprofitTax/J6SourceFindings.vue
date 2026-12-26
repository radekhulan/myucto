<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { RouteLocationRaw } from 'vue-router'
import { apiErrorMessage } from '@/api/errors'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6CurrentSourceHeader, J6SourceFindingFilter, J6SourceFindingGroup, J6SourceFindingLine, J6SourceFindingSummary } from '@/api/nonprofitTaxJ6Types'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { useAuthStore } from '@/stores/auth'
import { journalEntryLink, journalSourceLink } from '@/utils/journalSourceLink'
import J6BulkClassification from './J6BulkClassification.vue'

/**
 * Zjištění podkladů daňového posouzení za období mimo koncept. Souhrn se počítá na
 * vyžádání jedním průchodem podkladů, řádky se čtou po stránkách přes kurzor serveru.
 * Tlačítko „Zobrazit řádky“ a počty řádků ukazuje hlavička plochy (`showAll`, `totals`, `rowsShown`);
 * bez filtru skupiny vypíše seznam každý řádek jednou se všemi jeho zjištěními.
 * Proklik vede na prvotní doklad a vždy i na zápis v deníku (ne každý doklad umí upravit členění
 * řádku, např. rozpuštění časového rozlišení); řádky ke společné alokaci mají odkaz na společné alokace.
 */
const props = defineProps<{ supplierId: number; periodId: number; currentHash?: string; autoload?: boolean; bulk?: boolean }>()
const emit = defineEmits<{
  /** Hlavička podkladů ze souhrnu po hromadném doplnění: plocha ji převezme a obnoví podle ní koncept. */
  classified: [source: J6CurrentSourceHeader]
}>()
const JOINT_CODES = ['joint_allocation_required', 'joint_dimensions_changed']
/** Doplnění členění je neopraví: společná alokace má vlastní obrazovku, složený zápis fondu se stornuje a zaúčtuje znovu. */
const NOT_CLASSIFIABLE = [...JOINT_CODES, 'fund_entry_ambiguous']
const { t, locale } = useI18n()
const auth = useAuthStore()
/** Hromadné členění mění dimenze zápisů: jen s právem zápisu do účetnictví (server to ověří znovu). */
const canClassify = computed(() => auth.canWrite('accounting'))
const bulkOpen = ref(false)
const bulkAccount = ref<string | null>(null)
/** Hromadné doplnění proběhlo: panel s výsledkem zůstane, dokud ho uživatel nezavře, i když zjištění klesnou na nulu. */
const applied = ref(false)
const applying = ref(false)
/** Hlavičku podkladů po doplnění plocha ještě nepřevzala (i po neúspěšném souhrnu ji předá až další úspěšný). */
let handover = false

const summary = ref<J6SourceFindingSummary | null>(null)
const filter = ref<J6SourceFindingFilter | null>(null)
const lines = ref<J6SourceFindingLine[]>([])
const after = ref<string | null>(null)
const cursor = ref<string | null>(null)
const back = ref<(string | null)[]>([])
const loading = ref(false)
const error = ref('')
let ticket = 0

/** Bez souhrnu se neví; samé zjištění, které doplnění členění neopraví, by skončilo náhledem s nulou řádků. */
const classifiable = computed(() => !summary.value || summary.value.groups.some(group => !NOT_CLASSIFIABLE.includes(group.code)))
const filterLabel = computed(() => {
  const value = filter.value
  if (!value) return ''
  return [value.account, value.code ? findingLabel(value.code) : null].filter(Boolean).join(' · ')
})

function money(cents: number): string {
  return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(cents / 100)
}
function date(value: string): string {
  return new Intl.DateTimeFormat(locale.value).format(new Date(value + 'T00:00:00'))
}
function findingLabel(code: string): string {
  return t('nonprofitTax.findings.' + code)
}
function accountLabel(group: J6SourceFindingGroup): string {
  return group.account_name ? `${group.account_code} ${group.account_name}` : group.account_code
}
function needsJointAllocation(line: J6SourceFindingLine): boolean {
  return line.codes.some(code => JOINT_CODES.includes(code))
}
/** Souhrn spočítaný nad jinými podklady, než jaké ukazuje přehled stránky (deník se mezitím změnil). */
const changedSinceOverview = computed(() => Boolean(summary.value && props.currentHash && summary.value.source.input_hash !== props.currentHash))
function lineLink(line: J6SourceFindingLine): { to: RouteLocationRaw; document: boolean } {
  const to = journalSourceLink(line)
  return to ? { to, document: true } : { to: journalEntryLink(line.entry_id), document: false }
}

/** @returns true, když odpověď platí (nepřekryla ji novější akce ani jiné období) */
async function run<T>(work: () => Promise<T>, apply: (value: T) => void): Promise<boolean> {
  const current = ++ticket
  loading.value = true
  error.value = ''
  try {
    const value = await work()
    if (current !== ticket) return false
    apply(value)
    return true
  } catch (value) {
    if (current === ticket) error.value = apiErrorMessage(value, t('nonprofitTaxJ6.sourceFindings.error'))
    return false
  } finally {
    if (current === ticket) loading.value = false
  }
}
async function loadSummary(): Promise<boolean> {
  // Při přepočtu se staré počty nezobrazují, ani když přepočet selže.
  summary.value = null
  filter.value = null
  lines.value = []
  return run(() => nonprofitTaxJ6Api.sourceFindings(props.supplierId, props.periodId), value => {
    summary.value = value
    if (!handover) return
    handover = false
    emit('classified', value.source)
  })
}
/** Zásobník předchozích stránek se mění až po úspěšném načtení, aby chyba nepřeskočila stránku. */
async function loadLines(position: string | null, history?: (string | null)[]) {
  const selected = filter.value
  if (!selected) return
  await run(() => nonprofitTaxJ6Api.sourceFindingLines(props.supplierId, props.periodId, selected, position), page => {
    lines.value = page.rows
    after.value = page.after
    cursor.value = position
    if (history) back.value = history
  })
}
async function openLines(selected: J6SourceFindingFilter) {
  // Kurzor i historie patří předchozímu filtru; server by je pro nový odmítl.
  filter.value = selected
  lines.value = []
  after.value = null
  cursor.value = null
  back.value = []
  await loadLines(null, [])
}
function showLines(group: J6SourceFindingGroup) {
  return openLines({ account: group.account_code, code: group.code })
}
/** Všechny řádky se zjištěním; souhrn (počty pro hlavičku) se spočítá, jen když ještě není načtený. */
async function showAll() {
  if (loading.value || (!summary.value && !await loadSummary())) return
  if (summary.value?.line_count) await openLines({})
}
async function next() {
  if (!after.value) return
  await loadLines(after.value, [...back.value, cursor.value])
}
async function previous() {
  if (!back.value.length) return
  await loadLines(back.value[back.value.length - 1]!, back.value.slice(0, -1))
}

const bulkPanel = ref<{ $el?: HTMLElement } | null>(null)
/** Formulář je pod seznamem skupin, na úzké obrazovce i mimo ni: posune se na něj a předá mu fokus. */
function openBulk(account: string | null) {
  bulkAccount.value = account
  bulkOpen.value = true
  void nextTick(() => {
    const panel = bulkPanel.value?.$el
    panel?.scrollIntoView?.({ block: 'start', behavior: 'smooth' })
    if (document.hasFocus()) panel?.querySelector?.<HTMLElement>('input, select')?.focus({ preventScroll: true })
  })
}
/** Po rozhodnutí se souhrn spočítá znovu, aby bylo vidět, co zbývá; plocha z něj převezme hlavičku podkladů. */
async function onClassified() {
  applied.value = true
  handover = true
  await loadSummary()
}
function closeBulk() {
  bulkOpen.value = false
  applied.value = false
}

/** Proklik z blokace jinde na ploše: načte řádky, jen když ještě nejsou vidět (rozpracovaný seznam nezahodí). */
function ensureRows() {
  if (!rowsShown.value) void showAll()
}
/**
 * Počty řádků k doplnění a celkem, obojí ze stejné odpovědi. Řádek nejednoznačného složeného zápisu fondu není řádkem podkladů
 * (`row_count`), souhrn ho ale k doplnění počítá: bez přičtení by hlavička mohla ukázat víc řádků k doplnění než řádků celkem.
 */
const totals = computed(() => summary.value ? { lines: summary.value.line_count, rows: summary.value.source.row_count
  + summary.value.groups.reduce((sum, group) => sum + (group.code === 'fund_entry_ambiguous' ? group.line_count : 0), 0) } : null)
const rowsShown = computed(() => filter.value !== null && !(error.value && !lines.value.length))
const held = computed(() => bulkOpen.value && (applied.value || applying.value))
defineExpose({ ensureRows, showAll, totals, rowsShown, held, loading })

/** Proklik z průvodce uzávěrkou chce zjištění rovnou vidět, ne hledat tlačítko. */
onMounted(async () => {
  if (props.bulk && canClassify.value) {
    if (!await loadSummary()) return
    if (classifiable.value && canClassify.value) openBulk(null)
  }
  if (props.autoload || props.bulk) await showAll()
})

/**
 * Přehled přinesl jiné podklady, než nad jakými je souhrn: staré počty a řádky pryč. Panel hromadného doplnění zůstane.
 * Právě běžící souhrn je novější než přehled, ten se nechá doběhnout.
 */
watch(() => props.currentHash, hash => {
  if (!summary.value) {
    // Chyba dřívějšího souhrnu k novému přehledu nepatří.
    if (!loading.value) error.value = ''
    return
  }
  if (summary.value.source.input_hash === hash) return
  ticket++
  loading.value = false
  error.value = ''
  summary.value = null
  filter.value = null
  lines.value = []
  if (props.autoload) void showAll()
})
watch(() => [props.supplierId, props.periodId], () => {
  ticket++
  handover = false
  summary.value = null
  filter.value = null
  lines.value = []
  error.value = ''
  loading.value = false
})
</script>

<template>
  <div class="space-y-3 border-t border-neutral-200 pt-4 focus:outline-none" tabindex="-1" data-test="source-findings">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h3 class="font-semibold">{{ t('nonprofitTaxJ6.sourceFindings.title') }}</h3>
        <p class="max-w-3xl text-sm text-neutral-600">{{ t('nonprofitTaxJ6.sourceFindings.help') }}</p>
      </div>
      <div class="flex flex-wrap gap-2">
        <button v-if="canClassify && classifiable" type="button" data-test="source-findings-bulk" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="loading" @click="openBulk(null)">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.clipboardCheck" /></svg>
          {{ t('nonprofitTaxJ6.bulk.open') }}
        </button>
        <button v-if="summary" type="button" data-test="source-findings-load" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="loading" @click="loadSummary">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
          {{ t('nonprofitTaxJ6.sourceFindings.refresh') }}
        </button>
      </div>
    </div>
    <J6BulkClassification v-if="bulkOpen" ref="bulkPanel" :supplier-id="supplierId" :period-id="periodId" :account="bulkAccount" @applied="onClassified" @uncertain="onClassified" @running="value => { applying = value }" @close="closeBulk" />
    <p v-if="error" role="alert" class="rounded-lg border border-danger-300 bg-danger-50 p-3 text-sm text-danger-700">{{ error }}</p>
    <p v-if="loading" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.loading') }}</p>

    <template v-if="summary">
      <p v-if="changedSinceOverview" data-test="source-findings-changed" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">{{ t('nonprofitTaxJ6.sourceFindings.changed') }}</p>
      <p v-if="!summary.groups.length" class="rounded-lg border border-success-300 bg-success-50 p-3 text-sm text-success-700">{{ t('nonprofitTaxJ6.sourceFindings.none') }}</p>
      <!-- Úzká obrazovka: karty jako výpis podkladů konceptu; od sm tabulka jako Úplnost dokladů. -->
      <div v-if="summary.groups.length" class="space-y-2 sm:hidden">
        <article v-for="group in summary.groups" :key="'card:' + group.account_code + ':' + group.code" data-test="source-finding-group-card" class="rounded-lg border border-neutral-200 bg-surface p-3 text-sm">
          <div class="font-medium">{{ accountLabel(group) }}</div>
          <div class="mt-1 text-neutral-700">{{ findingLabel(group.code) }}</div>
          <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
            <span class="text-neutral-600">{{ t('nonprofitTaxJ6.sourceFindings.lines') }}: {{ group.line_count }}</span>
            <div class="flex flex-wrap gap-2">
              <button v-if="canClassify && !NOT_CLASSIFIABLE.includes(group.code)" type="button" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="loading" @click="openBulk(group.account_code)">
                <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.clipboardCheck" /></svg>{{ t('nonprofitTaxJ6.bulk.openForAccount') }}
              </button>
              <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading" @click="showLines(group)">
                <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.eye" /></svg>{{ t('nonprofitTaxJ6.sourceFindings.showLines') }}
              </button>
            </div>
          </div>
        </article>
      </div>
      <div v-if="summary.groups.length" class="hidden sm:block bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
            <tr>
              <th class="px-3 py-2 text-left font-medium">{{ t('nonprofitTaxJ6.sourceFindings.account') }}</th>
              <th class="px-3 py-2 text-left font-medium">{{ t('nonprofitTaxJ6.finding') }}</th>
              <th class="px-3 py-2 text-right font-medium">{{ t('nonprofitTaxJ6.sourceFindings.lines') }}</th>
              <th class="px-3 py-2 text-right font-medium"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="group in summary.groups" :key="group.account_code + ':' + group.code" data-test="source-finding-group" class="hover:bg-neutral-50">
              <td class="px-3 py-2">{{ accountLabel(group) }}</td>
              <td class="px-3 py-2">{{ findingLabel(group.code) }}</td>
              <td class="px-3 py-2 text-right whitespace-nowrap">{{ group.line_count }}</td>
              <td class="px-3 py-2 text-right">
                <div class="flex flex-wrap justify-end gap-2">
                  <button v-if="canClassify && !NOT_CLASSIFIABLE.includes(group.code)" type="button" data-test="source-finding-bulk" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="loading" @click="openBulk(group.account_code)">
                    <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.clipboardCheck" /></svg>{{ t('nonprofitTaxJ6.bulk.openForAccount') }}
                  </button>
                  <button type="button" data-test="source-finding-show" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading" @click="showLines(group)">
                    <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.eye" /></svg>{{ t('nonprofitTaxJ6.sourceFindings.showLines') }}
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>

    <template v-if="filter">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h4 class="text-sm font-semibold" data-test="source-finding-filter">{{ filterLabel ? t('nonprofitTaxJ6.sourceFindings.linesTitle', { filter: filterLabel }) : t('nonprofitTaxJ6.sourceFindings.linesAll') }}</h4>
        <button v-if="filterLabel" type="button" data-test="source-finding-all" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading" @click="showAll">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.list" /></svg>{{ t('nonprofitTaxJ6.sourceFindings.showAll') }}
        </button>
      </div>
      <div class="space-y-2 sm:hidden">
        <article v-for="line in lines" :key="'card:' + line.line_id" data-test="source-finding-line-card" class="rounded-lg border border-neutral-200 bg-surface p-3 text-sm">
          <div class="flex flex-wrap items-baseline justify-between gap-2">
            <strong>{{ line.document_no || '—' }}</strong>
            <span class="font-mono whitespace-nowrap">{{ money(line.amount_cents) }}</span>
          </div>
          <p class="text-xs text-neutral-600">{{ date(line.date) }} · {{ line.account_code }}<template v-if="line.description"> · {{ line.description }}</template></p>
          <div v-for="code in line.codes" :key="code" class="mt-1 text-xs text-warning-700">{{ findingLabel(code) }}</div>
          <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1">
            <RouterLink :to="lineLink(line).to" data-test="source-finding-card-link" class="text-xs font-medium text-primary-600 hover:underline whitespace-nowrap">
              {{ lineLink(line).document ? t('nonprofitTaxJ6.sourceFindings.openDocument') : t('nonprofitTaxJ6.sourceFindings.openEntry') }} →
            </RouterLink>
            <RouterLink v-if="lineLink(line).document" :to="journalEntryLink(line.entry_id)" data-test="source-finding-card-entry" class="text-xs font-medium text-primary-600 hover:underline whitespace-nowrap">
              {{ t('nonprofitTaxJ6.sourceFindings.openEntry') }} →
            </RouterLink>
            <RouterLink v-if="needsJointAllocation(line)" :to="{ name: 'accounting-joint-allocations' }" data-test="source-finding-card-joint" class="text-xs font-medium text-primary-600 hover:underline whitespace-nowrap">
              {{ t('nonprofitTaxJ6.sourceFindings.openJointAllocations') }} →
            </RouterLink>
          </div>
        </article>
        <p v-if="!lines.length && !loading && !error" class="text-sm text-neutral-600">{{ t(after ? 'nonprofitTaxJ6.sourceFindings.continueSearch' : 'nonprofitTaxJ6.empty') }}</p>
      </div>
      <div class="hidden sm:block bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
            <tr>
              <th class="px-3 py-2 text-left font-medium">{{ t('nonprofitTaxJ6.sourceFindings.date') }}</th>
              <th class="px-3 py-2 text-left font-medium">{{ t('nonprofitTaxJ6.sourceFindings.document') }}</th>
              <th class="px-3 py-2 text-left font-medium">{{ t('nonprofitTaxJ6.sourceFindings.account') }}</th>
              <th class="px-3 py-2 text-right font-medium">{{ t('nonprofitTaxJ6.sourceFindings.amount') }}</th>
              <th class="px-3 py-2 text-left font-medium">{{ t('nonprofitTaxJ6.finding') }}</th>
              <th class="px-3 py-2 text-right font-medium"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="line in lines" :key="line.line_id" data-test="source-finding-line" class="hover:bg-neutral-50">
              <td class="px-3 py-2 whitespace-nowrap">{{ date(line.date) }}</td>
              <td class="px-3 py-2">
                <div>{{ line.document_no || '—' }}</div>
                <div v-if="line.description" class="text-xs text-neutral-400">{{ line.description }}</div>
              </td>
              <td class="px-3 py-2 whitespace-nowrap">{{ line.account_code }}</td>
              <td class="px-3 py-2 text-right font-mono whitespace-nowrap">{{ money(line.amount_cents) }}</td>
              <td class="px-3 py-2">
                <div v-for="code in line.codes" :key="code" class="text-xs text-warning-700">{{ findingLabel(code) }}</div>
              </td>
              <td class="px-3 py-2 text-right">
                <RouterLink :to="lineLink(line).to" data-test="source-finding-link" class="text-xs font-medium text-primary-600 hover:underline whitespace-nowrap">
                  {{ lineLink(line).document ? t('nonprofitTaxJ6.sourceFindings.openDocument') : t('nonprofitTaxJ6.sourceFindings.openEntry') }} →
                </RouterLink>
                <RouterLink v-if="lineLink(line).document" :to="journalEntryLink(line.entry_id)" data-test="source-finding-entry" class="mt-1 block text-xs font-medium text-primary-600 hover:underline whitespace-nowrap">
                  {{ t('nonprofitTaxJ6.sourceFindings.openEntry') }} →
                </RouterLink>
                <RouterLink v-if="needsJointAllocation(line)" :to="{ name: 'accounting-joint-allocations' }" data-test="source-finding-joint" class="mt-1 block text-xs font-medium text-primary-600 hover:underline whitespace-nowrap">
                  {{ t('nonprofitTaxJ6.sourceFindings.openJointAllocations') }} →
                </RouterLink>
              </td>
            </tr>
            <tr v-if="!lines.length && !loading && !error">
              <td class="px-3 py-3 text-sm text-neutral-600" colspan="6">{{ t(after ? 'nonprofitTaxJ6.sourceFindings.continueSearch' : 'nonprofitTaxJ6.empty') }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="flex flex-wrap gap-2">
        <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading || !back.length" @click="previous"><svg class="h-4 w-4 shrink-0 rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.previous') }}</button>
        <button type="button" data-test="source-finding-next" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading || !after" @click="next"><svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}</button>
      </div>
    </template>
  </div>
</template>
