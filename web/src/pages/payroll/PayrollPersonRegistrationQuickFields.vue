<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import CountrySelect from '@/components/ui/CountrySelect.vue'
import DateInput from '@/components/ui/DateInput.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { todayIso } from './employmentLifecycleUi'

defineProps<{
  birthSurnameMasked: string | null
  incomplete: boolean
  disabled: boolean
}>()

const birthSurname = defineModel<string>('birthSurname', { required: true })
const birthDate = defineModel<string>('birthDate', { required: true })
const birthPlace = defineModel<string>('birthPlace', { required: true })
const birthCountry = defineModel<string>('birthCountry', { required: true })
const citizenship = defineModel<string>('citizenship', { required: true })
const sex = defineModel<string>('sex', { required: true })

const { t } = useI18n()
const inputClass = 'mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-payroll-500 focus:outline-none focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-100 disabled:text-neutral-500'
const labelClass = 'block text-xs font-medium text-neutral-600'
const sexOptions = computed(() => ['female', 'male', 'unspecified'].map(value => ({
  value,
  label: t(`payroll.people.profile.sex.${value}`),
})))
</script>

<template>
  <details
    class="group rounded-lg border border-neutral-200 bg-neutral-50"
    :open="incomplete"
    data-test="registration-identity"
  >
    <summary class="flex cursor-pointer list-none items-center gap-2 p-3 sm:p-4">
      <svg class="h-4 w-4 shrink-0 text-neutral-500 transition-transform group-open:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6" /></svg>
      <span class="min-w-0">
        <span class="block text-sm font-medium text-neutral-800">{{ t('payroll.people.quick_edit.registration_title') }}</span>
        <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.quick_edit.registration_hint') }}</span>
      </span>
    </summary>
    <fieldset :disabled="disabled" class="grid grid-cols-1 gap-3 border-t border-neutral-200 p-3 sm:grid-cols-2 sm:p-4 lg:grid-cols-3">
      <label :class="labelClass">
        {{ t('payroll.people.profile.birth_surname') }}
        <input
          v-model="birthSurname"
          maxlength="128"
          autocomplete="off"
          :placeholder="birthSurnameMasked ?? t('payroll.people.quick_edit.not_set')"
          :class="inputClass"
          data-test="quick-birth-surname"
        >
      </label>
      <label :class="labelClass">
        {{ t('payroll.people.profile.birth_date') }}
        <DateInput v-model="birthDate" :max="todayIso()" :disabled="disabled" :class="inputClass" data-test="quick-birth-date" />
      </label>
      <label :class="labelClass">
        {{ t('payroll.people.profile.sex_label') }}
        <SearchableSelect
          v-model="sex"
          class="mt-1"
          :options="sexOptions"
          :clearable="true"
          :disabled="disabled"
          accent="payroll"
          data-test="quick-sex"
        />
      </label>
      <label :class="labelClass">
        {{ t('payroll.people.profile.birth_place') }}
        <input v-model="birthPlace" maxlength="128" :class="inputClass" data-test="quick-birth-place">
      </label>
      <label :class="labelClass">
        {{ t('payroll.people.profile.birth_country') }}
        <CountrySelect v-model="birthCountry" class="mt-1" :disabled="disabled" accent="payroll" data-test="quick-birth-country" />
      </label>
      <label :class="labelClass">
        {{ t('payroll.people.profile.citizenship_country') }}
        <CountrySelect
          v-model="citizenship"
          class="mt-1"
          :disabled="disabled"
          accent="payroll"
          :additional-options="[{ value: 'XX', label: t('payroll.people.profile.stateless_citizenship'), secondary: 'XX' }]"
          data-test="quick-citizenship"
        />
      </label>
    </fieldset>
  </details>
</template>
