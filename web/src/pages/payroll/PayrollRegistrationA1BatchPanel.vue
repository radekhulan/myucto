<script setup lang="ts">
/*
 * Přihlášky zaměstnanců k podání (REGZEC A1) hromadně.
 *
 * Seznam vztahů, které ve zvoleném období trvají nebo začnou a u ČSSZ ještě
 * přihlášené nejsou. U každého ukáže, jestli je profil registrace úplný, co
 * v něm chybí a do kdy se má přihláška podat. Vybraným s úplným profilem
 * připraví přihlášku stejnou cestou jako karta vztahu; odesílá se jako
 * vždy až ve frontě K odeslání.
 */
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import {
  payrollApi,
  type PayrollRegistrationA1Defaults,
  type PayrollRegistrationA1DefaultsResult,
  type PayrollRegistrationA1BatchResult,
  type PayrollRegistrationA1Candidate,
  type PayrollRegzelEnvironment,
} from '@/api/payroll'
import { usePayrollRegistrationBatch } from './usePayrollRegistrationBatch'
import { useAuthStore } from '@/stores/auth'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { formatDate } from '@/composables/useFormat'
import DateInput from '@/components/ui/DateInput.vue'
import { loadPayrollJmhzOptions } from '@/composables/usePayrollJmhzOptions'
import CzIscoPicker from '@/components/payroll/CzIscoPicker.vue'
import { payrollQueryValue } from '@/pages/payroll/payrollAgendaLinks'

type BatchResult = PayrollRegistrationA1BatchResult['results'][number]

const PROBLEMS_SHOWN = 3
const SKIP_CODES = ['id_ppv', 'live_registration', 'predecessor', 'profile_incomplete', 'not_found']

const { t } = useI18n()
const auth = useAuthStore()
const route = useRoute()
const props = withDefaults(defineProps<{ useRouteRange?: boolean }>(), { useRouteRange: true })
const environment = defineModel<PayrollRegzelEnvironment>('environment', {
  default: 'production',
})

const { supplierId, busy, loading, loaded, error, success, selected, reset, loadCandidates, runBatches } = usePayrollRegistrationBatch()
const items = ref<PayrollRegistrationA1Candidate[]>([])
const ISO_DATE = /^\d{4}-\d{2}-\d{2}$/
const ISO_MONTH = /^(\d{4})-(\d{2})$/

function periodFromQuery(): { from: string, to: string } {
  if (!props.useRouteRange) return { from: '', to: '' }
  const queryFrom = payrollQueryValue(route.query, 'from')
  const queryTo = payrollQueryValue(route.query, 'to')
  const month = ISO_MONTH.exec(payrollQueryValue(route.query, 'period') ?? '')
  const monthFrom = month ? `${month[1]}-${month[2]}-01` : ''
  const monthTo = month
    ? `${month[1]}-${month[2]}-${String(new Date(Number(month[1]), Number(month[2]), 0).getDate()).padStart(2, '0')}`
    : ''
  return {
    from: queryFrom !== null && ISO_DATE.test(queryFrom) ? queryFrom : monthFrom,
    to: queryTo !== null && ISO_DATE.test(queryTo) ? queryTo : monthTo,
  }
}

const routeRange = computed(periodFromQuery)
const from = ref(routeRange.value.from)
const to = ref(routeRange.value.to)
const results = ref<Array<BatchResult & { employee_id: number, employee_name: string, employment_code: string }>>([])

const canWrite = computed(() => auth.canWrite('payroll.submissions'))
/*
 * Vztah, jehož okno přihlášky se ještě neotevřelo, se k přípravě nenabízí:
 * server by ho odmítl a řádek říká, od kdy půjde podat.
 */
function preparable(item: PayrollRegistrationA1Candidate): boolean {
  return item.complete && item.deadline?.too_early !== true
}

const selectable = computed(() => items.value.filter(preparable))
const allSelected = computed(
  () => selectable.value.length > 0
    && selectable.value.every(item => selected.value.includes(item.employment_id)),
)
const canSubmit = computed(() => canWrite.value && loaded.value && !busy.value && selected.value.length > 0)

function cardTarget(item: { employee_id: number, employment_id: number }) {
  return {
    name: 'payroll-people',
    query: {
      person: String(item.employee_id),
      employment: String(item.employment_id),
      panel: 'registration',
      ...(environment.value === 'test' ? { environment: 'test' } : {}),
    },
  }
}

const queueTarget = computed(() => ({ name: 'payroll-submissions-tab', params: { tab: 'queue' }, query: { environment: environment.value } }))

function profileBadge(item: PayrollRegistrationA1Candidate): string {
  if (item.profile_status === 'verified') return 'bg-success-50 text-success-700 ring-success-500/30'
  if (item.profile_status === 'draft') return 'bg-warning-50 text-warning-800 ring-warning-500/30'
  return 'bg-danger-50 text-danger-700 ring-danger-500/30'
}

function deadlineText(item: PayrollRegistrationA1Candidate): string {
  if (item.deadline === null) return t('payroll.registrationA1.deadline.unknown')
  if (!item.deadline.derived) return t('payroll.registrationA1.deadline.not_derived')
  const date = formatDate(item.deadline.due_on)
  if (item.deadline.too_early === true) {
    return t('payroll.registrationA1.deadline.from', {
      from: formatDate(item.deadline.earliest_registration_on),
      date,
    })
  }
  return item.deadline.overdue
    ? t('payroll.registrationA1.deadline.overdue', { date })
    : t('payroll.registrationA1.deadline.due', { date })
}

function resultText(result: BatchResult): string {
  if (result.status === 'prepared') {
    return t(
      result.created ? 'payroll.registrationA1.result.prepared' : 'payroll.registrationA1.result.existing',
      { id: result.submission_id ?? '' },
    )
  }
  if (result.code !== null && SKIP_CODES.includes(result.code)) {
    return t(`payroll.registrationA1.skip.${result.code}`)
  }
  return result.message ?? ''
}

const incomplete = computed(() => items.value.filter(item => item.profile_status !== 'verified'))
const defaultsOpen = ref(false)
const initialDefaults = {
  work_mode_code: '1',
  continuous_operation: 'no' as 'yes' | 'no' | '',
  workplace_city: '',
  position_name: '',
  leadership: 'no' as 'yes' | 'no' | '',
  profession_code: null as string | null,
  highest_education_code: '',
  overwrite: false,
  split_house_number: true,
}
const defaultsForm = ref({ ...initialDefaults })
const defaultsResult = ref<PayrollRegistrationA1DefaultsResult | null>(null)
const defaultsExcluded = ref<number[]>([])
const defaultsTargets = computed(() => incomplete.value.filter(item => !defaultsExcluded.value.includes(item.employment_id)))
const canApplyDefaults = computed(() => canWrite.value && loaded.value && !busy.value && defaultsTargets.value.length > 0)
const educationLevels = ref<Array<{ code: string, label: string }>>([])
const educationFailed = ref(false)

async function toggleDefaults(): Promise<void> {
  defaultsOpen.value = !defaultsOpen.value
  if (!defaultsOpen.value || educationLevels.value.length > 0) return
  educationFailed.value = false
  const options = await loadPayrollJmhzOptions()
  educationLevels.value = options?.education_levels ?? []
  educationFailed.value = options === null
}

function toggleDefaultsTarget(id: number): void {
  defaultsExcluded.value = defaultsExcluded.value.includes(id)
    ? defaultsExcluded.value.filter(value => value !== id)
    : [...defaultsExcluded.value, id]
}

function toggleAllDefaultsTargets(): void {
  defaultsExcluded.value = defaultsTargets.value.length === incomplete.value.length
    ? incomplete.value.map(item => item.employment_id)
    : []
}

function flag(value: 'yes' | 'no' | ''): boolean | null {
  return value === '' ? null : value === 'yes'
}

async function applyDefaults(): Promise<void> {
  if (!canApplyDefaults.value) return
  defaultsResult.value = null
  const form = { ...defaultsForm.value }
  const defaults: PayrollRegistrationA1Defaults = {
    work_mode_code: form.work_mode_code || null,
    continuous_operation: flag(form.continuous_operation),
    workplace_city: form.workplace_city.trim() || null,
    position_name: form.position_name.trim() || null,
    leadership: flag(form.leadership),
    profession_code: form.profession_code || null,
    highest_education_code: form.highest_education_code || null,
  }
  const merged: PayrollRegistrationA1DefaultsResult = { results: [], counts: { verified: 0, draft: 0, skipped: 0, failed: 0 } }
  await runBatches(
    defaultsTargets.value.map(item => item.employment_id),
    employment_ids => payrollApi.setRegistrationA1Defaults({
      employment_ids,
      defaults,
      overwrite: form.overwrite,
      split_house_number: form.split_house_number,
    }),
    response => {
      merged.results.push(...response.results)
      for (const key of Object.keys(merged.counts) as Array<keyof typeof merged.counts>) {
        merged.counts[key] += response.counts[key] ?? 0
      }
      defaultsResult.value = { results: merged.results, counts: { ...merged.counts } }
    },
    load,
    t('payroll.registrationA1.defaults.failed'),
  )
}

function toggle(id: number): void {
  selected.value = selected.value.includes(id)
    ? selected.value.filter(value => value !== id)
    : [...selected.value, id]
}

function toggleAll(): void {
  selected.value = allSelected.value
    ? []
    : selectable.value.map(item => item.employment_id)
}

function load(): Promise<void> {
  return loadCandidates(
    () => payrollApi.registrationA1Candidates(environment.value, {
      ...(from.value !== '' ? { from: from.value } : {}),
      ...(to.value !== '' ? { to: to.value } : {}),
    }),
    data => {
      items.value = data.items
      from.value = data.from
      to.value = data.to
      const available = new Set(selectable.value.map(item => item.employment_id))
      selected.value = selected.value.filter(id => available.has(id))
    },
    t('payroll.registrationA1.load_failed'),
  )
}

async function submit(): Promise<void> {
  if (!canSubmit.value) return
  const known = new Map(items.value.map(item => [item.employment_id, item]))
  const target = environment.value
  results.value = []
  defaultsResult.value = null
  await runBatches(
    selected.value,
    employment_ids => payrollApi.prepareRegistrationA1Batch({ environment: target, employment_ids }),
    response => {
      for (const result of response.results) {
        const item = known.get(result.employment_id)!
        results.value.push({
          ...result,
          employee_id: item.employee_id,
          employee_name: item.employee_name,
          employment_code: item.code,
        })
      }
      const prepared = results.value.filter(result => result.status === 'prepared').length
      success.value = t('payroll.registrationA1.done', { prepared, skipped: results.value.length - prepared })
    },
    load,
    t('payroll.registrationA1.submit_failed'),
  )
}

watch([from, to], () => {
  if (loading.value || busy.value) return
  loaded.value = false
  selected.value = []
  defaultsResult.value = null
  success.value = ''
}, { flush: 'sync' })

watch([supplierId, environment, () => routeRange.value.from, () => routeRange.value.to], ([, , nextFrom, nextTo], [, , lastFrom, lastTo]) => {
  reset()
  items.value = []
  results.value = []
  defaultsResult.value = null
  defaultsOpen.value = false
  defaultsExcluded.value = []
  defaultsForm.value = { ...initialDefaults }
  if (nextFrom !== lastFrom || nextTo !== lastTo) {
    from.value = nextFrom
    to.value = nextTo
  }
  void load()
}, { flush: 'sync' })

onMounted(() => {
  void load()
})
</script>

<template>
  <div class="space-y-4" data-test="registration-a1-panel">
    <div class="rounded-xl border border-neutral-200 bg-surface p-4 text-sm text-neutral-700">
      <h3 class="text-base font-semibold text-neutral-900">
        {{ t('payroll.registrationA1.title') }}
      </h3>
      <p class="mt-1 max-w-prose">
        {{ t('payroll.registrationA1.intro') }}
      </p>
      <p class="mt-2 max-w-prose text-xs text-neutral-500">
        {{ t('payroll.registrationA1.legal') }}
      </p>
    </div>

    <div
      v-if="error"
      class="rounded-xl border border-danger-500/30 bg-danger-50 p-4 text-sm text-danger-700"
      role="alert"
      data-test="registration-a1-error"
    >
      {{ error }}
    </div>
    <div
      v-if="success"
      class="rounded-xl border border-success-500/30 bg-success-50 p-4 text-sm text-success-700"
      role="status"
      data-test="registration-a1-success"
    >
      <p>
        {{ success }}
        <RouterLink
          :to="queueTarget"
          class="ml-1 font-medium underline underline-offset-2"
          data-test="registration-a1-queue-link"
        >
          {{ t('payroll.registrationA1.open_queue') }}
        </RouterLink>
      </p>
      <ul class="mt-2 space-y-1 text-xs" data-test="registration-a1-results">
        <li
          v-for="result in results"
          :key="result.employment_id"
          :class="result.status === 'prepared' ? 'text-success-700' : 'text-danger-700'"
          :data-test="`registration-a1-result-${result.employment_id}`"
        >
          <span class="font-medium">{{ result.employee_name }} ({{ result.employment_code }}):</span>
          {{ resultText(result) }}
          <RouterLink
            v-if="result.status === 'prepared' || result.code === 'live_registration'"
            :to="queueTarget"
            class="ml-1 font-medium underline underline-offset-2"
          >
            {{ t('payroll.registrationA1.result.open') }}
          </RouterLink>
          <RouterLink
            v-else-if="result.employee_id > 0"
            :to="cardTarget(result)"
            class="ml-1 font-medium underline underline-offset-2"
          >
            {{ t('payroll.registrationA1.open_profile') }}
          </RouterLink>
        </li>
      </ul>
    </div>

    <div class="rounded-xl border border-neutral-200 bg-surface p-4">
      <div class="flex flex-wrap items-end gap-3">
        <label class="text-xs font-medium text-neutral-700">
          {{ t('payroll.registrationA1.from') }}
          <DateInput
            v-model="from"
            :disabled="busy || loading"
            class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm text-neutral-900 sm:w-44"
            data-test="registration-a1-from"
          />
        </label>
        <label class="text-xs font-medium text-neutral-700">
          {{ t('payroll.registrationA1.to') }}
          <DateInput
            v-model="to"
            :disabled="busy || loading"
            class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm text-neutral-900 sm:w-44"
            data-test="registration-a1-to"
          />
        </label>
        <button
          type="button"
          :class="btnOutline('neutral')"
          class="whitespace-nowrap"
          :disabled="loading || busy"
          data-test="registration-a1-reload"
          @click="load"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.cycle" />
          </svg>
          {{ t('payroll.registrationA1.reload') }}
        </button>
        <button
          type="button"
          :class="btnFilled('primary')"
          class="whitespace-nowrap"
          :disabled="!canSubmit"
          data-test="registration-a1-submit"
          @click="submit"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.check" />
          </svg>
          {{ busy
            ? t('common.loading')
            : t('payroll.registrationA1.submit', { count: selected.length }) }}
        </button>
      </div>
    </div>

    <div v-if="canWrite && loaded && incomplete.length > 0" class="rounded-xl border border-warning-500/30 bg-warning-50 p-4 text-sm" data-test="registration-a1-defaults">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <p class="max-w-prose text-neutral-800">{{ t('payroll.registrationA1.defaults.intro', { count: incomplete.length }) }}</p>
        <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" data-test="registration-a1-defaults-toggle" @click="toggleDefaults">
          {{ t(defaultsOpen ? 'payroll.registrationA1.defaults.close' : 'payroll.registrationA1.defaults.open') }}
        </button>
      </div>
      <form v-if="defaultsOpen" class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3" @submit.prevent="applyDefaults">
        <label class="text-xs font-medium text-neutral-700">
          {{ t('payroll.registrationA1.defaults.work_mode') }}
          <select v-model="defaultsForm.work_mode_code" class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="registration-a1-defaults-work-mode">
            <option value="">{{ t('payroll.registrationA1.defaults.keep') }}</option>
            <option v-for="code in ['1', '2', '3', '4']" :key="code" :value="code">{{ t(`payroll.registrationA1.defaults.work_modes.${code}`) }}</option>
          </select>
        </label>
        <label class="text-xs font-medium text-neutral-700">
          {{ t('payroll.registrationA1.defaults.continuous_operation') }}
          <select v-model="defaultsForm.continuous_operation" class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm">
            <option value="">{{ t('payroll.registrationA1.defaults.keep') }}</option>
            <option value="no">{{ t('common.no') }}</option>
            <option value="yes">{{ t('common.yes') }}</option>
          </select>
        </label>
        <label class="text-xs font-medium text-neutral-700">
          {{ t('payroll.registrationA1.defaults.leadership') }}
          <select v-model="defaultsForm.leadership" class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm">
            <option value="">{{ t('payroll.registrationA1.defaults.keep') }}</option>
            <option value="no">{{ t('common.no') }}</option>
            <option value="yes">{{ t('common.yes') }}</option>
          </select>
        </label>
        <label class="text-xs font-medium text-neutral-700">
          {{ t('payroll.registrationA1.defaults.position_name') }}
          <input v-model="defaultsForm.position_name" type="text" maxlength="255" class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="registration-a1-defaults-position">
        </label>
        <label class="text-xs font-medium text-neutral-700">
          {{ t('payroll.registrationA1.defaults.workplace_city') }}
          <input v-model="defaultsForm.workplace_city" type="text" maxlength="255" class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm">
        </label>
        <div class="text-xs font-medium text-neutral-700">
          {{ t('payroll.registrationA1.defaults.profession_code') }}
          <CzIscoPicker v-model="defaultsForm.profession_code" :effective-on="to || null" categories-only class="mt-1" data-test="registration-a1-defaults-profession" />
        </div>
        <label class="text-xs font-medium text-neutral-700">
          {{ t('payroll.registrationA1.defaults.highest_education_code') }}
          <select v-model="defaultsForm.highest_education_code" class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="registration-a1-defaults-education">
            <option value="">{{ t('payroll.registrationA1.defaults.keep') }}</option>
            <option v-for="option in educationLevels" :key="option.code" :value="option.code">{{ option.code }} · {{ option.label }}</option>
          </select>
          <span v-if="educationFailed" class="mt-1 block text-danger-700" role="alert">{{ t('payroll.registrationA1.defaults.education_failed') }}</span>
        </label>
        <fieldset class="text-xs text-neutral-700 sm:col-span-2 lg:col-span-3" data-test="registration-a1-defaults-targets">
          <legend class="font-medium">{{ t('payroll.registrationA1.defaults.targets') }}</legend>
          <p class="mt-0.5 text-neutral-500">{{ t('payroll.registrationA1.defaults.targets_hint') }}</p>
          <div class="mt-1 flex max-h-40 flex-wrap gap-x-4 gap-y-1 overflow-y-auto">
            <label class="flex items-center gap-2 font-medium">
              <input type="checkbox" :checked="defaultsTargets.length === incomplete.length" :disabled="busy" data-test="registration-a1-defaults-targets-all" @change="toggleAllDefaultsTargets">
              {{ t('payroll.registrationA1.defaults.targets_all') }}
            </label>
            <label v-for="item in incomplete" :key="item.employment_id" class="flex items-center gap-2">
              <input type="checkbox" :checked="!defaultsExcluded.includes(item.employment_id)" :disabled="busy" :data-test="`registration-a1-defaults-target-${item.employment_id}`" @change="toggleDefaultsTarget(item.employment_id)">
              {{ item.employee_name }}
            </label>
          </div>
        </fieldset>
        <div class="space-y-1 text-xs text-neutral-700 sm:col-span-2 lg:col-span-3">
          <label class="flex items-center gap-2">
            <input v-model="defaultsForm.split_house_number" type="checkbox">
            {{ t('payroll.registrationA1.defaults.split_house_number') }}
          </label>
          <label class="flex items-center gap-2">
            <input v-model="defaultsForm.overwrite" type="checkbox">
            {{ t('payroll.registrationA1.defaults.overwrite') }}
          </label>
        </div>
        <div class="sm:col-span-2 lg:col-span-3">
          <button type="submit" :class="btnFilled('primary')" class="whitespace-nowrap" :disabled="!canApplyDefaults" data-test="registration-a1-defaults-apply">
            {{ busy ? t('common.loading') : t('payroll.registrationA1.defaults.apply', { count: defaultsTargets.length }, defaultsTargets.length) }}
          </button>
        </div>
      </form>
    </div>
    <div v-if="defaultsResult" class="rounded-xl border border-neutral-200 bg-surface p-4 text-sm" role="status" data-test="registration-a1-defaults-result">
      {{ t('payroll.registrationA1.defaults.done', defaultsResult.counts) }}
      <p v-for="row in defaultsResult.results.filter(result => result.message)" :key="row.employment_id" class="mt-1 text-danger-700">
        {{ items.find(item => item.employment_id === row.employment_id)?.employee_name ?? row.employment_id }}: {{ row.message }}
      </p>
    </div>

    <div v-if="loading" class="h-40 animate-pulse rounded-xl bg-neutral-100" />
    <div
      v-else-if="loaded && items.length === 0"
      class="rounded-xl border border-neutral-200 bg-surface p-4 text-sm text-neutral-600"
      data-test="registration-a1-empty"
    >
      {{ t('payroll.registrationA1.empty') }}
    </div>
    <div v-else-if="loaded" class="overflow-x-auto rounded-xl border border-neutral-200 bg-surface">
      <table class="min-w-full divide-y divide-neutral-200 text-sm" data-test="registration-a1-table">
        <thead class="bg-neutral-50 text-left text-xs font-medium text-neutral-600">
          <tr>
            <th class="px-3 py-2">
              <input
                type="checkbox"
                :checked="allSelected"
                :disabled="selectable.length === 0 || !canWrite || busy"
                :aria-label="t('payroll.registrationA1.select_all')"
                data-test="registration-a1-select-all"
                @change="toggleAll"
              >
            </th>
            <th class="px-3 py-2">{{ t('payroll.registrationA1.col.person') }}</th>
            <th class="px-3 py-2">{{ t('payroll.registrationA1.col.period') }}</th>
            <th class="px-3 py-2">{{ t('payroll.registrationA1.col.profile') }}</th>
            <th class="px-3 py-2">{{ t('payroll.registrationA1.col.deadline') }}</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-neutral-100">
          <tr
            v-for="item in items"
            :key="item.employment_id"
            :data-test="`registration-a1-row-${item.employment_id}`"
          >
            <td class="px-3 py-2 align-top">
              <input
                type="checkbox"
                :checked="selected.includes(item.employment_id)"
                :disabled="!preparable(item) || !canWrite || busy"
                :aria-label="t('payroll.registrationA1.select_one', { name: item.employee_name })"
                :data-test="`registration-a1-select-${item.employment_id}`"
                @change="toggle(item.employment_id)"
              >
            </td>
            <td class="px-3 py-2 align-top">
              <p class="font-medium text-neutral-900">{{ item.employee_name }}</p>
              <p class="text-xs text-neutral-500">{{ item.code }}</p>
              <p
                v-for="warning in item.warnings"
                :key="warning.code"
                class="mt-1 max-w-sm text-xs text-warning-800"
                :data-test="`registration-a1-warning-${item.employment_id}`"
              >
                {{ t(`payroll.registrationA1.warning.${warning.code}`, { code: warning.employment_code }) }}
              </p>
            </td>
            <td class="whitespace-nowrap px-3 py-2 align-top text-xs text-neutral-700">
              {{ item.start_date ? formatDate(item.start_date) : '?' }}
              –
              {{ item.end_date ? formatDate(item.end_date) : t('payroll.registrationA1.open_ended') }}
            </td>
            <td class="px-3 py-2 align-top">
              <span
                class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1"
                :class="profileBadge(item)"
                :data-test="`registration-a1-profile-${item.employment_id}`"
              >
                {{ t(`payroll.registrationA1.profile.${item.profile_status}`) }}
              </span>
              <ul
                v-if="item.problems.length > 0"
                class="mt-1 max-w-md list-disc space-y-0.5 pl-4 text-xs text-neutral-600"
                :data-test="`registration-a1-problems-${item.employment_id}`"
              >
                <li v-for="(problem, index) in item.problems.slice(0, PROBLEMS_SHOWN)" :key="index">
                  {{ problem.message }}
                </li>
                <li v-if="item.problems.length > PROBLEMS_SHOWN" class="list-none text-neutral-500">
                  {{ t('payroll.registrationA1.more_problems', { count: item.problems.length - PROBLEMS_SHOWN }) }}
                </li>
              </ul>
              <p
                v-else-if="item.profile_status === 'draft'"
                class="mt-1 max-w-md text-xs text-neutral-600"
                :data-test="`registration-a1-unsaved-${item.employment_id}`"
              >
                {{ t('payroll.registrationA1.draft_ready_to_save') }}
              </p>
              <RouterLink
                :to="cardTarget(item)"
                :class="btnOutline(item.complete ? 'neutral' : 'warning')"
                class="mt-1 whitespace-nowrap"
                :data-test="`registration-a1-open-${item.employment_id}`"
              >
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path :d="ICONS.eye" />
                </svg>
                {{ t('payroll.registrationA1.open_profile') }}
              </RouterLink>
            </td>
            <td class="px-3 py-2 align-top text-xs">
              <p
                :class="item.deadline?.overdue ? 'font-medium text-danger-700' : 'text-neutral-700'"
                :data-test="`registration-a1-deadline-${item.employment_id}`"
              >
                {{ deadlineText(item) }}
              </p>
              <p v-if="item.after_pre_registration" class="mt-1 text-neutral-500">
                {{ t('payroll.registrationA1.deadline.after_p1') }}
              </p>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
