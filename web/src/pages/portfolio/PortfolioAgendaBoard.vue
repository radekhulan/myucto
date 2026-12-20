<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { portfolioAgendasApi, type AgendaAutoSetupResult, type AgendaBoard, type AgendaCompany, type AgendaPeriod, type CompanyAgenda } from '@/api/portfolioAgendas'
import { apiErrorMessage } from '@/api/errors'
import { useToast } from '@/composables/useToast'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import EmptyState from '@/components/ui/EmptyState.vue'
import Modal from '@/components/ui/Modal.vue'
import PortfolioAgendaSetup from './PortfolioAgendaSetup.vue'
import PortfolioAgendaAutoSetup from './PortfolioAgendaAutoSetup.vue'
import PortfolioAgendaPeriodDialog from './PortfolioAgendaPeriodDialog.vue'
import PortfolioAgendaPeriodBadge from './PortfolioAgendaPeriodBadge.vue'

const emit = defineEmits<{ open: [companyId: number, path: string] }>()
const route = useRoute()
const router = useRouter()
const { t, locale } = useI18n()
const now = new Date()
const board = ref<AgendaBoard | null>(null)
const loading = ref(false)
const error = ref('')
const search = ref('')
const setup = ref(false)
const autoSetup = ref(false)
const toast = useToast()
const selection = ref<{ company: AgendaCompany; code: string; period: AgendaPeriod } | null>(null)
const yearSelection = ref<{ company: AgendaCompany; code: string; agenda: CompanyAgenda } | null>(null)
const year = computed(() => intQuery(route.query.agendaYear, 2000, 2199, now.getFullYear()))
const month = computed(() => intQuery(route.query.agendaMonth, 1, 12, now.getMonth() + 1))
const annual = computed(() => route.query.agendaRange === 'year')
const monthOptions = computed(() => {
  const format = new Intl.DateTimeFormat(locale.value, { month: 'long', timeZone: 'UTC' })
  return Array.from({ length: 12 }, (_, i) => ({ value: i + 1, label: format.format(Date.UTC(2024, i, 1)) }))
})
const companies = computed(() => board.value?.companies ?? [])
const catalog = computed(() => board.value?.catalog ?? [])
const editable = computed(() => companies.value.filter(company => company.can_edit && Object.keys(company.agendas).length > 0))
const columns = computed(() => catalog.value.filter(({ code }) => companies.value.some(c => c.agendas[code]?.total)))
const searchedCompanies = computed(() => {
  const query = search.value.trim().toLocaleLowerCase(locale.value)
  return query ? companies.value.filter(c => c.name.toLocaleLowerCase(locale.value).includes(query) || c.ic?.includes(query)) : companies.value
})
const availableColumns = computed(() => columns.value.filter(({ code }) => searchedCompanies.value.some(c => c.agendas[code]?.total)))
const selectedCode = computed(() => catalog.value.find(({ code }) => code === route.query.agendaCode)?.code ?? '')
const status = computed(() => route.query.agendaStatus === 'open' || route.query.agendaStatus === 'attention' ? route.query.agendaStatus : 'all')
const agendaChoices = computed(() => catalog.value.filter(column => column.code === selectedCode.value || availableColumns.value.includes(column)))
const shownColumns = computed(() => selectedCode.value ? catalog.value.filter(({ code }) => code === selectedCode.value) : availableColumns.value)
const matching = computed(() => searchedCompanies.value.filter(company =>
  shownColumns.value.some(({ code }) => company.agendas[code]?.periods.some(period =>
    status.value === 'all' || (status.value === 'attention' ? period.attention !== null : !period.completed)))))
const button = 'flex min-h-11 w-full cursor-pointer flex-wrap items-center justify-between gap-2 rounded-md p-1.5 text-left hover:bg-neutral-50 focus-visible:outline focus-visible:outline-primary-500'
let generation = 0

function intQuery(query: unknown, min: number, max: number, fallback: number): number {
  if (typeof query !== 'string' || !/^\d+$/.test(query)) return fallback
  const parsed = Number(query)
  return parsed >= min && parsed <= max ? parsed : fallback
}

async function load() {
  const request = ++generation
  loading.value = true
  error.value = ''
  try {
    const data = await portfolioAgendasApi.overview(year.value, annual.value ? null : month.value)
    if (request !== generation) return
    board.value = data
  } catch (e) {
    if (request === generation) error.value = apiErrorMessage(e)
  } finally {
    if (request === generation) loading.value = false
  }
}

watch([year, month, annual], () => { void load() }, { immediate: true })

function updateFilters(code: string, nextStatus: string) {
  void router.replace({ query: {
    ...route.query,
    agendaCode: code || undefined,
    agendaStatus: nextStatus === 'all' ? undefined : nextStatus,
  } })
}

function clearFilters() {
  search.value = ''
  updateFilters('', 'all')
}

function updateRange(nextYear = year.value, nextMonth = month.value, nextAnnual = annual.value) {
  if (!Number.isInteger(nextYear) || nextYear < 2000 || nextYear > 2199) return
  void router.replace({ query: { ...route.query, agendaYear: String(nextYear), agendaMonth: String(nextMonth), agendaRange: nextAnnual ? 'year' : 'month' } })
}

function yearChanged(event: Event) {
  const input = event.target as HTMLInputElement
  if (!input.validity.valid || !input.value) {
    input.value = String(year.value)
    return
  }
  updateRange(input.valueAsNumber)
}

function step(offset: number) {
  if (annual.value) {
    updateRange(year.value + offset)
    return
  }
  const date = new Date(Date.UTC(year.value, month.value - 1 + offset, 1))
  updateRange(date.getUTCFullYear(), date.getUTCMonth() + 1)
}

function inspect(company: AgendaCompany, code: string) {
  const agenda = company.agendas[code]
  if (!agenda?.periods.length) return
  if (annual.value) yearSelection.value = { company, code, agenda }
  else selectPeriod(company, code, agenda.periods[0]!)
}

function origin(agenda: CompanyAgenda): string {
  const defaults = agenda.periods.filter(period => period.default_reason).length
  return t(defaults === 0 ? 'portfolio.agendas.rule_custom' : defaults === agenda.total ? 'portfolio.agendas.rule_automatic' : 'portfolio.agendas.rule_mixed')
}

function selectPeriod(company: AgendaCompany, code: string, period: AgendaPeriod) {
  selection.value = { company, code, period }
}

function openSource(path: string) {
  if (selection.value) emit('open', selection.value.company.id, path)
}

function autoSaved(result: AgendaAutoSetupResult) {
  autoSetup.value = false
  const message = t('portfolio.agendas.auto.saved', { rules: result.rules, companies: result.companies })
  if (result.skipped.length) toast.warning(`${message} ${t('portfolio.agendas.auto.skipped', { n: result.skipped.length })}`)
  else toast.success(message)
  void load()
}

function saved() {
  setup.value = false
  selection.value = null
  yearSelection.value = null
  void load()
}
</script>

<template>
  <section class="agenda-board min-w-0 max-w-full" data-test="agenda-board">
    <div class="mb-4 flex flex-wrap items-end gap-3">
      <div class="flex flex-wrap gap-1" role="group" :aria-label="t('portfolio.agendas.range')">
        <button type="button" :aria-pressed="!annual" :class="!annual ? btnFilled('primary') : btnOutline('neutral')" data-test="agenda-view-month"
          @click="updateRange(year, month, false)">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.calendar" /></svg>
          {{ t('portfolio.agendas.monthly') }}
        </button>
        <button type="button" :aria-pressed="annual" :class="annual ? btnFilled('primary') : btnOutline('neutral')" data-test="agenda-view-year"
          @click="updateRange(year, month, true)">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.table" /></svg>
          {{ t('portfolio.agendas.yearly') }}
        </button>
      </div>
      <div class="flex flex-wrap items-end gap-1.5">
        <button type="button" :class="btnOutline('neutral')" :title="t('portfolio.agendas.previous')" :aria-label="t('portfolio.agendas.previous')" @click="step(-1)">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
        </button>
        <label v-if="!annual" class="flex flex-col gap-1 text-xs text-neutral-600">
          {{ t('portfolio.agendas.month') }}
          <select :value="month" class="h-9 max-w-36 rounded-md border border-neutral-300 bg-surface px-2 text-sm text-neutral-900"
            data-test="agenda-month" @change="updateRange(year, Number(($event.target as HTMLSelectElement).value))">
            <option v-for="option in monthOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
          </select>
        </label>
        <label class="flex flex-col gap-1 text-xs text-neutral-600">
          {{ t('portfolio.agendas.year') }}
          <input type="number" :value="year" min="2000" max="2199" step="1" class="h-9 w-20 rounded-md border border-neutral-300 bg-surface px-2 text-sm text-neutral-900"
            data-test="agenda-year" @change="yearChanged">
        </label>
        <button type="button" :class="btnOutline('neutral')" :title="t('portfolio.agendas.next')" :aria-label="t('portfolio.agendas.next')" @click="step(1)">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
        </button>
      </div>
      <div v-if="editable.length" class="flex flex-wrap gap-1.5">
        <button type="button" :class="btnOutline('primary')" class="whitespace-nowrap" data-test="agenda-auto-setup" @click="autoSetup = true">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.clipboardCheck" /></svg>
          {{ t('portfolio.agendas.auto.button') }}
        </button>
        <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" data-test="agenda-setup" @click="setup = true">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
          {{ t('portfolio.agendas.configure') }}
        </button>
      </div>
    </div>

    <p v-if="loading && !board" class="py-5 text-sm text-neutral-600" role="status">{{ t('common.loading') }}</p>
    <EmptyState v-else-if="error" variant="failed" boxed :title="error" @action="load" />
    <EmptyState v-else-if="!columns.length && !selectedCode" boxed icon="calendar" :title="t('portfolio.agendas.empty')" />
    <template v-else>
      <div class="agenda-filters mb-3 grid min-w-0 grid-cols-[minmax(0,1.16fr)_minmax(0,1fr)] gap-2">
        <input v-model="search" type="search" :placeholder="t('portfolio.search_placeholder')" :aria-label="t('portfolio.search_placeholder')"
          class="col-span-2 h-9 min-w-0 w-full rounded-md border border-neutral-300 bg-surface px-2 text-sm" data-test="agenda-search">
        <select :value="selectedCode" :aria-label="t('portfolio.agendas.agenda')" class="h-9 w-full min-w-0 rounded-md border border-neutral-300 bg-surface px-2 text-sm"
          data-test="agenda-filter-code" @change="updateFilters(($event.target as HTMLSelectElement).value, status)">
          <option value="">{{ t('portfolio.agendas.all') }}</option>
          <option v-for="column in agendaChoices" :key="column.code" :value="column.code">{{ t(`portfolio.agendas.catalog.${column.code}`) }}</option>
        </select>
        <select :value="status" :aria-label="t('portfolio.agendas.filter_status')" class="h-9 w-full min-w-0 rounded-md border border-neutral-300 bg-surface px-2 text-sm"
          data-test="agenda-filter-status" @change="updateFilters(selectedCode, ($event.target as HTMLSelectElement).value)">
          <option value="all">{{ t('portfolio.agendas.all_statuses') }}</option>
          <option value="open">{{ t('portfolio.agendas.open_periods') }}</option>
          <option value="attention">{{ t('portfolio.agendas.attention') }}</option>
        </select>
      </div>
      <p v-if="loading" class="mb-2 text-sm" role="status">{{ t('common.loading') }}</p>
      <EmptyState v-if="!matching.length" boxed variant="filtered" @action="clearFilters" />
      <template v-else>
        <div class="agenda-matrix max-w-full overflow-auto rounded-lg border border-neutral-200" :aria-busy="loading" data-test="agenda-matrix">
          <table class="w-full table-fixed border-separate border-spacing-0 text-sm" :style="{ minWidth: `${14 + shownColumns.length * 9}rem` }">
            <colgroup><col class="w-56"><col v-for="column in shownColumns" :key="column.code"></colgroup>
            <thead>
              <tr class="bg-neutral-100 text-neutral-800">
                <th scope="col" class="sticky left-0 z-10 min-w-40 max-w-56 border-b border-neutral-200 bg-neutral-100 p-2 text-left">{{ t('portfolio.agendas.company') }}</th>
                <th v-for="column in shownColumns" :key="column.code" scope="col" class="break-words border-b border-neutral-200 p-2 text-left">
                  {{ t(`portfolio.agendas.catalog.${column.code}`) }}
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="company in matching" :key="company.id" :data-agenda-company="company.id">
                <th scope="row" class="sticky left-0 z-10 max-w-56 break-words border-b border-r border-neutral-200 bg-surface p-2 text-left align-top">
                  {{ company.name }}<span v-if="company.ic" class="block text-xs font-normal text-neutral-600">{{ company.ic }}</span>
                </th>
                <td v-for="column in shownColumns" :key="column.code" class="border-b border-neutral-200 p-1 align-top">
                  <button v-if="company.agendas[column.code]?.total" type="button" :class="button" :disabled="loading" :data-agenda-code="column.code" @click="inspect(company, column.code)">
                    <span class="min-w-0">
                      <span v-if="annual" class="font-medium tabular-nums">{{ t('portfolio.agendas.progress', { completed: company.agendas[column.code]!.completed, total: company.agendas[column.code]!.total }) }}</span>
                      <PortfolioAgendaPeriodBadge v-else :period="company.agendas[column.code]!.periods[0]!" />
                      <span class="block text-xs text-neutral-600">{{ origin(company.agendas[column.code]!) }}</span>
                    </span>
                    <svg class="h-4 w-4 shrink-0 text-neutral-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
                  </button>
                  <span v-else class="px-2 text-neutral-500" :aria-label="t('portfolio.agendas.not_scheduled')">–</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="agenda-company-list min-w-0 space-y-3" data-test="agenda-company-list" :aria-busy="loading">
          <article v-for="company in matching" :key="company.id" class="rounded-lg border border-neutral-200 bg-surface p-3" :data-agenda-company="company.id">
            <h2 class="mb-2 break-words text-sm font-semibold">{{ company.name }}</h2>
            <div class="grid gap-1 sm:grid-cols-2">
              <template v-for="column in shownColumns" :key="column.code">
                <button v-if="company.agendas[column.code]?.total" type="button" :class="button" :disabled="loading" :data-agenda-code="column.code" @click="inspect(company, column.code)">
                  <span class="min-w-0 break-words text-sm font-medium">
                    {{ t(`portfolio.agendas.catalog.${column.code}`) }}
                    <span class="block text-xs font-normal text-neutral-600">{{ origin(company.agendas[column.code]!) }}</span>
                  </span>
                  <span v-if="annual" class="text-xs tabular-nums">{{ t('portfolio.agendas.progress', { completed: company.agendas[column.code]!.completed, total: company.agendas[column.code]!.total }) }}</span>
                  <PortfolioAgendaPeriodBadge v-else :period="company.agendas[column.code]!.periods[0]!" />
                </button>
              </template>
            </div>
          </article>
        </div>
      </template>
    </template>

    <PortfolioAgendaAutoSetup v-if="autoSetup" :year="year" @close="autoSetup = false" @saved="autoSaved" />
    <PortfolioAgendaSetup v-if="setup && board" :companies="editable" :catalog="board.catalog" :year="year" :month="annual ? null : month" @close="setup = false" @saved="saved" />
    <Modal v-if="yearSelection && !selection" :title="t(`portfolio.agendas.catalog.${yearSelection.code}`)" width-class="max-w-lg" @close="yearSelection = null">
      <div class="space-y-2" data-test="agenda-year-periods">
        <p class="break-words text-sm font-medium">{{ yearSelection.company.name }} · {{ year }}</p>
        <button v-for="period in yearSelection.agenda.periods" :key="period.start" type="button" :class="button" class="border border-neutral-200"
          @click="selectPeriod(yearSelection.company, yearSelection.code, period)">
          <PortfolioAgendaPeriodBadge :period="period" show-period />
          <svg class="h-4 w-4 shrink-0 text-neutral-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
        </button>
      </div>
    </Modal>
    <PortfolioAgendaPeriodDialog v-if="selection" :company="selection.company" :code="selection.code" :period="selection.period"
      @close="selection = null" @saved="saved" @open="openSource" />
  </section>
</template>

<style scoped>
.agenda-board { container-type: inline-size; }
.agenda-matrix { display: none; }
@container (min-width: 38rem) {
  .agenda-filters { grid-template-columns: minmax(0, 1fr) repeat(2, minmax(0, 11rem)); }
  .agenda-filters input { grid-column: auto; }
}
@container (min-width: 46rem) {
  .agenda-matrix { display: block; }
  .agenda-company-list { display: none; }
}
</style>
