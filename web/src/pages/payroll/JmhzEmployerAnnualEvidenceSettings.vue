<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  payrollApi,
  type PayrollJmhzEmployerAnnualEvidenceView,
} from '@/api/payroll'
import { apiErrorMessage } from '@/api/errors'
import { useToast } from '@/composables/useToast'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'

const props = defineProps<{ canWrite: boolean }>()
const { t, locale } = useI18n()
const toast = useToast()
/*
 * Roční údaje zaměstnavatele se posílají v PROSINCOVÉM hlášení, takže se
 * vyplňují až v lednu — po přelomu roku. Předvyplněný běžný rok proto mířil
 * o rok vedle a evidence je jen přírůstková: omylem uložený ročník už ze
 * seznamu nezmizí a příští prosinec se z něj tiše čerpá. Do konce března
 * proto nabízíme rok, za který se hlásí.
 */
function defaultReportYear(): number {
  const now = new Date()
  const year = now.getMonth() <= 2 ? now.getFullYear() - 1 : now.getFullYear()

  return Math.max(2026, year)
}

/**
 * Rok z odkazu (`?year=RRRR`). Blokace hlášení vede na rok HLÁŠENÉHO období:
 * dřív se formulář otevřel na výchozím roce, který bývá vyplněný, a účetní
 * musela rok přepsat ručně a znovu načíst, aby viděla, co opravdu chybí.
 *
 * Čte se z adresy, ne přes router: sekce je vložená do nastavení mezd a její
 * testy router nemají.
 */
function requestedReportYear(): number | null {
  if (typeof window === 'undefined') return null
  const query = Object.fromEntries(new URLSearchParams(window.location.search))
  const year = Number(query.year)

  return Number.isInteger(year) && year >= 2026 && year <= 2100 ? year : null
}

const reportYear = ref(requestedReportYear() ?? defaultReportYear())
/** Od roku 2027 nese hlášení typy kolektivních smluv každý měsíc, ne jen v prosinci. */
const monthlyFrom2027 = computed(() => reportYear.value >= 2027)
const view = ref<PayrollJmhzEmployerAnnualEvidenceView | null>(null)
const loading = ref(false)
const saving = ref(false)
const loadFailed = ref(false)
const showValidation = ref(false)
const collectiveTypes = ref<string[]>([])
const ownershipForm = ref('')
const averageHeadcount = ref('')
const averageDisabledHeadcount = ref('')
const officeId = ref<number | null>(null)
const evidenceReference = ref('')

const HEADCOUNT_PATTERN = /^\d{1,7}(?:[.,]\d{1,2})?$/

/**
 * Chybějící údaje pojmenované po polích, ne jedním „zkontrolujte formulář".
 *
 * Všechny čtyři vyžaduje ČSSZ: jsou to přímo atributy roční evidence
 * zaměstnavatele (JMHZ, roční věta) a bez nich se hlášení nesestaví. Tlačítko
 * proto zůstává KLIKATELNÉ a chybějící pole vypíše — zašedlé tlačítko bez věty
 * byla slepá ulička, ze které účetní neviděla, co doplnit.
 */
/*
 * Chybějící pole nese vedle věty i to, KDE se vyplňuje.
 *
 * Souhrn pod formulářem uměl říct „chybí průměrný přepočtený počet
 * zaměstnanců", ale ne kam jít — pole jsou čtyři a jedno z nich je fieldset
 * zaškrtávátek. Roční evidence se vyplňuje jednou za rok, takže si formulář
 * nikdo nepamatuje. Položka souhrnu je proto klikací a pole se otevře
 * a vysvítí.
 */
const collectiveField = ref<HTMLFieldSetElement | null>(null)
const ownershipField = ref<HTMLSelectElement | null>(null)
const headcountField = ref<HTMLInputElement | null>(null)
const disabledHeadcountField = ref<HTMLInputElement | null>(null)

const problems = computed<Array<{ key: string, text: string }>>(() => {
  const list: Array<{ key: string, text: string }> = []
  if (collectiveTypes.value.length === 0) {
    list.push({
      key: 'collective_types',
      text: t('payroll.employer.jmhz_annual.validation.collective_types'),
    })
  }
  if (ownershipForm.value === '') {
    list.push({
      key: 'ownership',
      text: t('payroll.employer.jmhz_annual.validation.ownership'),
    })
  }
  if (!HEADCOUNT_PATTERN.test(averageHeadcount.value.trim())) {
    list.push({
      key: 'average_headcount',
      text: t('payroll.employer.jmhz_annual.validation.average_headcount'),
    })
  }
  if (!HEADCOUNT_PATTERN.test(averageDisabledHeadcount.value.trim())) {
    list.push({
      key: 'average_disabled_headcount',
      text: t('payroll.employer.jmhz_annual.validation.average_disabled_headcount'),
    })
  }
  return list
})

function focusProblem(key: string): void {
  const element = ({
    collective_types: collectiveField.value,
    ownership: ownershipField.value,
    average_headcount: headcountField.value,
    average_disabled_headcount: disabledHeadcountField.value,
  } as Record<string, HTMLElement | null>)[key] ?? null
  if (element === null) return
  element.scrollIntoView({ behavior: 'smooth', block: 'center' })
  element.focus()
  element.classList.add('ring-2', 'ring-payroll-500', 'ring-offset-1')
  window.setTimeout(
    () => element.classList.remove('ring-2', 'ring-payroll-500', 'ring-offset-1'),
    2000,
  )
}

const valid = computed(() => problems.value.length === 0)

function decimal(hundredths: number): string {
  return (hundredths / 100).toFixed(2)
}

function fill(response: PayrollJmhzEmployerAnnualEvidenceView): void {
  view.value = response
  const evidence = response.evidence
  // Rok bez uložených údajů se předvyplní návrhem; uloží ho až uživatel.
  const suggestion = response.suggestion
  collectiveTypes.value = evidence?.collective_agreement_types
    ?? suggestion.previous_year?.collective_agreement_types ?? []
  ownershipForm.value = evidence?.ownership_form ?? suggestion.previous_year?.ownership_form ?? ''
  averageHeadcount.value = decimal(evidence?.average_headcount_hundredths ?? suggestion.average_headcount_hundredths)
  // Nad 25 zaměstnanců se počet OZP vykazuje, proto ho musí zadat člověk.
  averageDisabledHeadcount.value = evidence
    ? decimal(evidence.average_disabled_headcount_hundredths)
    : suggestion.headcount_reported ? '' : decimal(0)
  officeId.value = evidence?.ozp_reporting_office_id ?? null
  evidenceReference.value = evidence?.evidence_reference ?? ''
}

async function load(): Promise<void> {
  loading.value = true
  showValidation.value = false
  try {
    fill(await payrollApi.jmhzEmployerAnnualEvidence(reportYear.value))
    loadFailed.value = false
  } catch (error) {
    // Bez tohohle příznaku zůstala po selhání jen prázdná sekce a toast, který
    // za pár vteřin zmizel — obrazovka pak vypadala, že za rok není co evidovat.
    loadFailed.value = true
    toast.error(apiErrorMessage(error, t('payroll.employer.jmhz_annual.load_failed')))
  } finally {
    loading.value = false
  }
}

function toggleCollective(code: string): void {
  if (collectiveTypes.value.includes(code)) {
    collectiveTypes.value = collectiveTypes.value.filter(value => value !== code)
    return
  }
  collectiveTypes.value = code === '0'
    ? ['0']
    : [...collectiveTypes.value.filter(value => value !== '0'), code]
}

async function save(): Promise<void> {
  showValidation.value = true
  if (!props.canWrite || !valid.value || saving.value) return
  saving.value = true
  try {
    fill(await payrollApi.saveJmhzEmployerAnnualEvidence(reportYear.value, {
      expected_revision_id: view.value?.evidence?.id ?? null,
      collective_agreement_types: collectiveTypes.value,
      ownership_form: ownershipForm.value,
      average_headcount: averageHeadcount.value.trim(),
      average_disabled_headcount: averageDisabledHeadcount.value.trim(),
      ozp_reporting_office_id: officeId.value,
      evidence_reference: evidenceReference.value.trim() || null,
    }))
    toast.success(t('payroll.employer.jmhz_annual.saved'))
  } catch (error) {
    toast.error(apiErrorMessage(error, t('payroll.employer.jmhz_annual.save_failed')))
  } finally {
    saving.value = false
  }
}

function createdAt(value: string): string {
  const date = new Date(value)
  return Number.isNaN(date.getTime())
    ? value
    : new Intl.DateTimeFormat(locale.value, { dateStyle: 'medium', timeStyle: 'short' })
        .format(date)
}

onMounted(load)
</script>

<template>
  <section
    id="jmhz-employer-annual-evidence"
    class="scroll-mt-20 rounded-xl border border-neutral-200 bg-surface p-5"
    data-test="jmhz-employer-annual"
  >
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 class="text-base font-semibold text-neutral-900">
          {{ t('payroll.employer.jmhz_annual.title') }}
        </h2>
        <p class="mt-1 max-w-3xl text-sm text-neutral-500">
          {{ t(monthlyFrom2027
            ? 'payroll.employer.jmhz_annual.subtitle_2027'
            : 'payroll.employer.jmhz_annual.subtitle') }}
        </p>
      </div>
      <div class="flex flex-wrap items-end gap-2">
        <label class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">
            {{ t('payroll.employer.jmhz_annual.year') }}
          </span>
          <input
            v-model.number="reportYear"
            type="number"
            min="2026"
            max="2100"
            class="h-9 w-28 rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900"
          >
        </label>
        <button type="button" :class="btnOutline('neutral')" :disabled="loading" @click="load">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path :d="ICONS.cycle" />
          </svg>
          {{ t('payroll.employer.jmhz_annual.load') }}
        </button>
      </div>
    </div>

    <div v-if="loading" class="mt-4 text-sm text-neutral-500">…</div>

    <div
      v-else-if="loadFailed && !view"
      class="mt-4 rounded-md border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
      role="alert"
      data-test="jmhz-annual-load-failed"
    >
      <p>{{ t('payroll.employer.jmhz_annual.load_failed') }}</p>
      <button type="button" :class="[btnOutline('danger'), 'mt-3']" @click="load">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <path :d="ICONS.cycle" />
        </svg>
        {{ t('payroll.employer.jmhz_annual.load') }}
      </button>
    </div>

    <template v-else-if="view">
      <div
        v-if="view.evidence"
        class="mt-4 flex flex-wrap gap-x-5 gap-y-1 rounded-md bg-neutral-50 px-3 py-2 text-xs text-neutral-600"
      >
        <span>{{ t('payroll.employer.jmhz_annual.revision', { revision: view.evidence.revision_no }) }}</span>
        <span>{{ createdAt(view.evidence.created_at) }}</span>
        <span>{{ t('payroll.employer.jmhz_annual.disabled_share', { value: decimal(view.evidence.disabled_share_hundredths) }) }}</span>
      </div>

      <div
        class="mt-4 rounded-md border border-primary-500/30 bg-primary-50 px-3 py-2 text-sm text-neutral-700"
        data-test="jmhz-annual-suggestion"
      >
        <p>
          {{ t('payroll.employer.jmhz_annual.suggestion.headcount', {
            value: decimal(view.suggestion.average_headcount_hundredths).replace('.', ','),
            employees: view.suggestion.employees,
          }) }}
          <template v-if="view.suggestion.other_relations > 0">
            {{ t('payroll.employer.jmhz_annual.suggestion.other', { count: view.suggestion.other_relations }) }}
          </template>
        </p>
        <p v-if="!view.suggestion.headcount_reported" class="mt-1">
          {{ t('payroll.employer.jmhz_annual.suggestion.not_reported') }}
        </p>
        <p v-if="!view.evidence" class="mt-1">
          {{ view.suggestion.previous_year
            ? t('payroll.employer.jmhz_annual.suggestion.prefilled_previous', { year: view.suggestion.previous_year.report_year })
            : t('payroll.employer.jmhz_annual.suggestion.prefilled') }}
        </p>
      </div>

      <fieldset ref="collectiveField" class="mt-4" tabindex="-1">
        <legend class="text-sm font-medium text-neutral-800">
          {{ t(monthlyFrom2027
            ? 'payroll.employer.jmhz_annual.collective_types_2027'
            : 'payroll.employer.jmhz_annual.collective_types') }}
        </legend>
        <div class="mt-2 grid gap-2 lg:grid-cols-2">
          <label
            v-for="entry in view.collective_agreement_types"
            :key="entry.item_code"
            class="flex items-start gap-2 rounded-md border border-neutral-200 px-3 py-2 text-sm text-neutral-700"
          >
            <input
              type="checkbox"
              class="mt-0.5"
              :checked="collectiveTypes.includes(entry.item_code)"
              :disabled="!canWrite"
              :data-test="`jmhz-annual-collective-${entry.item_code}`"
              @change="toggleCollective(entry.item_code)"
            >
            <span>{{ entry.item_code }} - {{ entry.label }}</span>
          </label>
        </div>
      </fieldset>

      <div class="mt-4 grid gap-4 sm:grid-cols-2">
        <label class="block sm:col-span-2">
          <span class="mb-1 block text-xs font-medium text-neutral-600">
            {{ t('payroll.employer.jmhz_annual.ownership') }}
          </span>
          <select
            ref="ownershipField"
            v-model="ownershipForm"
            :disabled="!canWrite"
            data-test="jmhz-annual-ownership"
            class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900"
          >
            <option value="">{{ t('payroll.employer.jmhz_annual.choose') }}</option>
            <option v-for="entry in view.ownership_forms" :key="entry.item_code" :value="entry.item_code">
              {{ entry.item_code }} - {{ entry.label }}
            </option>
          </select>
        </label>
        <label class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">
            {{ t('payroll.employer.jmhz_annual.average_headcount') }}
          </span>
          <input
            ref="headcountField"
            v-model="averageHeadcount"
            type="text"
            inputmode="decimal"
            :disabled="!canWrite"
            data-test="jmhz-annual-headcount"
            placeholder="0,00"
            class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-right text-sm tabular-nums text-neutral-900"
          >
        </label>
        <label class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">
            {{ t('payroll.employer.jmhz_annual.average_disabled_headcount') }}
          </span>
          <input
            ref="disabledHeadcountField"
            v-model="averageDisabledHeadcount"
            type="text"
            inputmode="decimal"
            :disabled="!canWrite"
            data-test="jmhz-annual-disabled-headcount"
            placeholder="0,00"
            class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-right text-sm tabular-nums text-neutral-900"
          >
        </label>
        <label class="block sm:col-span-2">
          <span class="mb-1 block text-xs font-medium text-neutral-600">
            {{ t('payroll.employer.jmhz_annual.office') }}
          </span>
          <select
            v-model="officeId"
            :disabled="!canWrite"
            class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900"
          >
            <option :value="null">{{ t('payroll.employer.jmhz_annual.all_offices') }}</option>
            <option v-for="office in view.offices" :key="office.id" :value="office.id">
              {{ office.code }} - {{ office.name }}
            </option>
          </select>
          <span class="mt-1 block text-xs text-neutral-500">
            {{ t('payroll.employer.jmhz_annual.office_hint') }}
          </span>
        </label>
        <label class="block sm:col-span-2">
          <span class="mb-1 block text-xs font-medium text-neutral-600">
            {{ t('payroll.employer.jmhz_annual.reference') }}
          </span>
          <input
            v-model="evidenceReference"
            type="text"
            maxlength="500"
            :disabled="!canWrite"
            class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900"
          >
        </label>
      </div>

      <!--
        Souhrn chybějících polí. Vypíše se až po pokusu o uložení, aby
        nezpochybňoval formulář, do kterého uživatel teprve začal psát.
      -->
      <div
        v-if="showValidation && problems.length > 0"
        class="mt-4 rounded-md border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
        role="alert"
        data-test="jmhz-annual-validation"
      >
        <p class="font-medium">{{ t('payroll.employer.jmhz_annual.validation.title') }}</p>
        <ul class="mt-2 list-disc space-y-1 pl-5">
          <li v-for="problem in problems" :key="problem.key">
            <button
              type="button"
              class="text-left underline decoration-dotted underline-offset-2 hover:text-danger-900"
              :data-test="`jmhz-annual-validation-link-${problem.key}`"
              @click="focusProblem(problem.key)"
            >
              {{ problem.text }}
            </button>
          </li>
        </ul>
      </div>

      <div class="mt-4 flex flex-wrap justify-end gap-2">
        <button
          type="button"
          :class="btnFilled('primary')"
          :disabled="!canWrite || saving"
          data-test="jmhz-employer-annual-save"
          @click="save"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path :d="ICONS.check" />
          </svg>
          {{ saving ? t('common.saving') : t('common.save') }}
        </button>
      </div>
    </template>
  </section>
</template>
