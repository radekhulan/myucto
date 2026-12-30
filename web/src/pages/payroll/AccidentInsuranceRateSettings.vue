<script setup lang="ts">
import { formatDate } from '@/composables/useFormat'
import { computed, onMounted, reactive, ref } from 'vue'
import { isAxiosError } from 'axios'
import { useI18n } from 'vue-i18n'
import { payrollApi, type PayrollAccidentInsuranceRate } from '@/api/payroll'
import { useToast } from '@/composables/useToast'
import { btnFilled, ICONS } from '@/components/ui/buttonStyles'
import AccidentInsuranceRatePicker from '@/components/payroll/AccidentInsuranceRatePicker.vue'
import DateInput from '@/components/ui/DateInput.vue'

const props = defineProps<{ canWrite: boolean }>()

const { t } = useI18n()
const toast = useToast()
const loading = ref(true)
const saving = ref(false)
const showValidation = ref(false)
const rates = ref<PayrollAccidentInsuranceRate[]>([])

/**
 * Sazby přílohy č. 2 vyhlášky č. 125/1993 Sb. ve znění vyhlášky č. 487/2001 Sb.
 *
 * Slouží JEN k nezávaznému upozornění „tohle v příloze není" — sazba se
 * neomezuje na tenhle výčet. Sazebník je pravda o příloze, ne o tom, co smí
 * účetní zadat: může mít od pojišťovny doloženo něco jiného a aplikace jí do
 * toho nemá mluvit. Autoritativní zdroj hodnot je připnutý číselník na serveru
 * (`AccidentInsuranceRateSchedule`), tenhle seznam je jeho zrcadlo pro rychlou
 * kontrolu bez čekání na odpověď; že se obě strany nerozejdou, hlídá
 * AccidentInsuranceRateScheduleIntegrityTest.
 */
const ANNEX_RATES = [50.4, 10.5, 9.8, 8.4, 7, 5.6, 4.2, 2.8]

function localDate(): string {
  const now = new Date()
  const year = now.getFullYear()
  const month = String(now.getMonth() + 1).padStart(2, '0')
  const day = String(now.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

const form = reactive({
  institution_code: '',
  rate_per_mille: '',
  effective_from: localDate(),
})

const current = computed(() => rates.value[0] ?? null)
/**
 * Kód pojišťovny zůstává povinný: úrazové pojištění se platí právě jedné ze
 * dvou zákonných pojišťoven (§ 205d zák. č. 65/1965 Sb. v přechodném režimu) a
 * bez jejího kódu neví aplikace, komu má odvod poslat.
 */
const institutionCodeValid = computed(() => /^[A-Z0-9][A-Z0-9._-]{0,31}$/.test(form.institution_code.trim().toUpperCase()))
const rateValid = computed(() => {
  const value = form.rate_per_mille.trim().replace(',', '.')
  return /^[0-9]{1,3}(\.[0-9]{1,2})?$/.test(value) && Number(value) > 0 && Number(value) <= 1000
})
const dateValid = computed(() => form.effective_from !== '')
const formValid = computed(() => institutionCodeValid.value && rateValid.value && dateValid.value)

/**
 * Co brání přidání sazby. Do teď se tlačítko dalo zmáčknout a NESTALO SE NIC —
 * jediná stopa po odmítnutí bylo `aria-invalid`, které vidí čtečka obrazovky
 * a nikdo jiný.
 */
const problems = computed<string[]>(() => {
  const list: string[] = []
  if (!institutionCodeValid.value) {
    list.push(t('payroll.employer.accident_insurance.validation.institution_code'))
  }
  if (!rateValid.value) {
    list.push(t('payroll.employer.accident_insurance.validation.rate_per_mille'))
  }
  if (!dateValid.value) {
    list.push(t('payroll.employer.accident_insurance.validation.effective_from'))
  }
  return list
})

/**
 * Sazba je platné číslo, ale žádná ze sazeb přílohy č. 2. Není to chyba —
 * uložit ji jde. Je to jen upozornění, protože nejčastější příčinou je překlep.
 */
const rateOutsideAnnex = computed(() => {
  if (!rateValid.value) return false
  const value = Number(form.rate_per_mille.trim().replace(',', '.'))
  return !ANNEX_RATES.includes(value)
})

async function load() {
  loading.value = true
  try {
    rates.value = await payrollApi.accidentInsuranceRates()
  } catch {
    toast.error(t('payroll.employer.accident_insurance.load_failed'))
  } finally {
    loading.value = false
  }
}

/** Sazebník sazbu jen vloží do pole — uloží se až tlačítkem „Přidat sazbu". */
function applyRate(rate: string): void {
  form.rate_per_mille = rate
}

async function addRate() {
  showValidation.value = true
  if (!props.canWrite || !formValid.value) return
  saving.value = true
  try {
    await payrollApi.createAccidentInsuranceRate({
      institution_code: form.institution_code.trim().toUpperCase(),
      rate_per_mille: form.rate_per_mille.trim().replace(',', '.'),
      effective_from: form.effective_from,
    })
    await load()
    form.rate_per_mille = ''
    showValidation.value = false
    toast.success(t('payroll.employer.accident_insurance.saved'))
  } catch (error: unknown) {
    const message = isAxiosError<{ error?: { message?: string } }>(error)
      ? error.response?.data?.error?.message : null
    toast.error(message || t('payroll.employer.accident_insurance.save_failed'))
  } finally {
    saving.value = false
  }
}

onMounted(load)
</script>

<template>
  <section class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6">
    <div class="mb-5">
      <h2 class="text-lg font-semibold text-neutral-900">{{ t('payroll.employer.accident_insurance.title') }}</h2>
      <p class="mt-1 max-w-3xl text-sm text-neutral-500">{{ t('payroll.employer.accident_insurance.subtitle') }}</p>
      <p class="mt-1 max-w-3xl text-xs text-neutral-500">{{ t('payroll.employer.accident_insurance.rate_source_hint') }}</p>
    </div>

    <div v-if="loading" class="h-24 animate-pulse rounded-lg bg-neutral-100" />

    <template v-else>
      <p v-if="current" class="mb-4 text-sm text-neutral-700">
        {{ t('payroll.employer.accident_insurance.current', {
          rate: current.rate_per_mille,
          institution: current.institution_code,
          date: formatDate(current.effective_from),
        }) }}
      </p>
      <p v-else class="mb-4 text-sm text-warning-700">{{ t('payroll.employer.accident_insurance.not_set') }}</p>

      <div v-if="rates.length > 0" class="mb-5 overflow-x-auto">
        <table class="min-w-full divide-y divide-neutral-200 text-sm">
          <thead>
            <tr class="text-left text-xs uppercase tracking-wide text-neutral-500">
              <th class="px-3 py-2">{{ t('payroll.employer.accident_insurance.effective_from') }}</th>
              <th class="px-3 py-2">{{ t('payroll.employer.accident_insurance.institution_code') }}</th>
              <th class="px-3 py-2">{{ t('payroll.employer.accident_insurance.rate_per_mille') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="rate in rates" :key="rate.id">
              <td class="px-3 py-2 font-mono">{{ formatDate(rate.effective_from) }}</td>
              <td class="px-3 py-2 font-mono">{{ rate.institution_code }}</td>
              <td class="px-3 py-2">{{ rate.rate_per_mille }} ‰</td>
            </tr>
          </tbody>
        </table>
      </div>

      <AccidentInsuranceRatePicker
        class="mb-5"
        :can-write="canWrite"
        :current-rate="form.rate_per_mille"
        @select="applyRate"
      />

      <!-- `items-start`, ne `items-end`: pod prvním polem visí vysvětlivka, takže
           zarovnání na spodní hranu posunulo jeho input nahoru a popisky sloupců
           se rozešly. Zarovnáním na horní hranu sedí popisky i vstupy v řadě. -->
      <div v-if="canWrite" class="grid grid-cols-1 gap-4 sm:grid-cols-3 sm:items-start">
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.accident_insurance.institution_code') }}</span>
          <input
            v-model="form.institution_code"
            type="text"
            maxlength="32"
            autocomplete="off"
            :aria-invalid="showValidation && !institutionCodeValid"
            class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 font-mono text-sm uppercase text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20"
          >
          <span
            v-if="showValidation && !institutionCodeValid"
            class="mt-1 block text-xs text-danger-600"
            data-testid="accident-institution-code-error"
          >{{ t('payroll.employer.accident_insurance.validation.institution_code') }}</span>
          <span v-else class="mt-1 block text-xs text-neutral-500">{{ t('payroll.employer.accident_insurance.institution_code_hint') }}</span>
        </label>
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.accident_insurance.rate_per_mille') }}</span>
          <input
            v-model="form.rate_per_mille"
            type="text"
            inputmode="decimal"
            maxlength="6"
            :aria-invalid="showValidation && !rateValid"
            class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20"
          >
          <span
            v-if="showValidation && !rateValid"
            class="mt-1 block text-xs text-danger-600"
            data-testid="accident-rate-error"
          >{{ t('payroll.employer.accident_insurance.validation.rate_per_mille') }}</span>
          <span
            v-else-if="rateOutsideAnnex"
            class="mt-1 block text-xs text-warning-700"
            data-testid="accident-rate-outside-annex"
          >{{ t('payroll.employer.accident_insurance.rate_outside_annex') }}</span>
        </label>
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.accident_insurance.effective_from') }}</span>
          <DateInput
            v-model="form.effective_from"
            class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm" />
        </label>
        <div class="sm:col-span-3">
          <div
            v-if="showValidation && problems.length > 0"
            class="mb-3 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
            role="alert"
            data-testid="accident-validation"
          >
            <p class="font-medium">{{ t('payroll.employer.accident_insurance.validation.title') }}</p>
            <ul class="mt-2 list-disc space-y-1 pl-5">
              <li v-for="problem in problems" :key="problem">{{ problem }}</li>
            </ul>
          </div>
          <button type="button" :class="btnFilled('primary')" :disabled="saving" @click="addRate">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
            {{ saving ? t('common.saving') : t('payroll.employer.accident_insurance.add_rate') }}
          </button>
        </div>
      </div>
    </template>
  </section>
</template>
