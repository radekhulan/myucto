<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import { taxApi, type EetOffProjection, type EetOffTerms } from '@/api/tax'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { formatMoney } from '@/composables/useFormat'

const props = defineProps<{ year: number; terms: EetOffTerms }>()
const { t } = useI18n()
const priorIncome = ref<number | ''>('')
const months = ref<number | ''>(12)
const busy = ref(false)
const error = ref('')
const result = ref<EetOffProjection | null>(null)

const exceedsLimit = computed(() => typeof priorIncome.value === 'number' && priorIncome.value > props.terms.prior_income_limit)
const formValid = computed(() => typeof priorIncome.value === 'number' && priorIncome.value >= 0 && !exceedsLimit.value
  && typeof months.value === 'number' && Number.isInteger(months.value) && months.value >= 1 && months.value <= 12)

watch([priorIncome, months], () => {
  result.value = null
  error.value = ''
})

async function calculate() {
  if (!formValid.value || busy.value || typeof priorIncome.value !== 'number' || typeof months.value !== 'number') return
  busy.value = true
  error.value = ''
  try {
    result.value = await taxApi.projectEetOff({ year: props.year, months: months.value, prior_income: priorIncome.value })
  } catch (exception) {
    error.value = apiErrorMessage(exception, t('tax.eet_off_estimate_failed'))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <details class="rounded-lg border border-neutral-200 bg-surface shadow-sm">
    <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-neutral-800">
      {{ t('tax.eet_off_estimate_title') }}
    </summary>
    <form class="space-y-3 border-t border-neutral-200 p-4" @submit.prevent="calculate">
      <p class="text-sm text-neutral-600">
        {{ t('tax.eet_off_estimate_intro', { amount: formatMoney(terms.monthly_surcharge, 'CZK') }) }}
      </p>
      <div class="grid gap-3 sm:grid-cols-2">
        <label class="text-sm font-medium text-neutral-800">
          {{ t('tax.eet_off_prior_income', { year: year - 1 }) }}
          <input
            v-model.number="priorIncome" type="number" step="0.01" min="0" required :disabled="busy"
            class="mt-1 block h-9 w-full rounded-md border border-neutral-300 bg-surface px-2.5"
            data-test="tax-eet-off-prior-income"
          >
          <span class="mt-1 block text-xs font-normal text-neutral-500">{{ t('tax.eet_off_prior_income_hint') }}</span>
        </label>
        <label class="text-sm font-medium text-neutral-800">
          {{ t('tax.eet_off_months') }}
          <input
            v-model.number="months" type="number" step="1" min="1" max="12" required :disabled="busy"
            class="mt-1 block h-9 w-full rounded-md border border-neutral-300 bg-surface px-2.5"
            data-test="tax-eet-off-months"
          >
        </label>
      </div>
      <p v-if="exceedsLimit" class="text-sm text-warning-700" role="status">
        {{ t('tax.eet_off_limit_exceeded', { limit: formatMoney(terms.prior_income_limit, 'CZK') }) }}
      </p>
      <p v-if="error" class="text-sm text-danger-700" role="alert">{{ error }}</p>
      <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <button type="submit" :class="btnOutlineSm('primary')" :disabled="busy || !formValid">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.coin" />
          </svg>
          {{ busy ? t('common.loading') : t('tax.eet_off_calculate') }}
        </button>
        <a
          href="https://eet.gov.cz/cs/eet-off/jak-a-kdy-se-prihlasit-k-rezimu-eet-off"
          target="_blank" rel="noopener noreferrer" class="text-sm text-primary-700 underline"
        >{{ t('tax.eet_off_how_to_enrol') }}</a>
      </div>
      <dl v-if="result" class="grid gap-x-4 gap-y-2 text-sm sm:grid-cols-3" aria-live="polite" data-test="tax-eet-off-result">
        <div>
          <dt class="text-neutral-600">{{ t('tax.eet_off_base_advance') }}</dt>
          <dd class="font-semibold">{{ formatMoney(result.monthly_base_advance, 'CZK') }}</dd>
        </div>
        <div>
          <dt class="text-neutral-600">{{ t('tax.eet_off_increased_advance') }}</dt>
          <dd class="font-semibold">{{ formatMoney(result.monthly_with_surcharge, 'CZK') }}</dd>
        </div>
        <div>
          <dt class="text-neutral-600">{{ t('tax.eet_off_total_surcharge') }}</dt>
          <dd class="font-semibold">{{ formatMoney(result.total_surcharge, 'CZK') }}</dd>
        </div>
      </dl>
    </form>
  </details>
</template>
