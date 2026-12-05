<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { ICONS } from '@/components/ui/buttonStyles'
import type { PayrollEmploymentTermsPayload } from '@/api/payroll'
import { searchRuianAddresses, type RuianAddress } from '@/api/ruian'

const props = defineProps<{
  terms: PayrollEmploymentTermsPayload
  disabled: boolean
  inputClass: string
  invalid: boolean
}>()
const inputId = useId()
const input = ref<HTMLInputElement | null>(null)
const emit = defineEmits<{ select: [code: string] }>()
const { t } = useI18n()
const options = ref<RuianAddress[]>([])
const status = ref<'idle' | 'loading' | 'empty' | 'error'>('idle')
let active: AbortController | undefined

const addressOptions = computed(() => options.value.map(({ code, address }) => ({
  value: code, label: address, secondary: code,
})))

const query = computed(() => {
  const terms = props.terms
  const street = terms.jmhz_workplace_street?.trim()
  const house = [terms.jmhz_workplace_house_number, terms.jmhz_workplace_orientation_number].filter(Boolean).join('/')
  if (!terms.work_place || (!street && !house)) return ''
  // ČÚZK zná Prahu pod poštovním názvem, CISOB pod názvem „Hlavní město Praha“.
  const city = terms.work_place.replace(/^Hlavní město Praha$/i, 'Praha')
  return [street, house, terms.jmhz_workplace_postal_code?.replace(/\s/g, ''), city].filter(Boolean).join(' ')
})

function reset() {
  active?.abort()
  active = undefined
  options.value = []
  status.value = 'idle'
}
watch([() => props.terms, () => props.disabled, query, () => props.terms.jmhz_workplace_address_point_code], reset)
onBeforeUnmount(reset)

async function search(setOpen: (open: boolean) => void) {
  reset()
  input.value?.focus()
  setOpen(true)
  const request = new AbortController()
  active = request
  status.value = 'loading'
  const timeout = setTimeout(() => request.abort(), 10000)
  try {
    const matches = await searchRuianAddresses(query.value, request.signal)
    if (active !== request) return
    options.value = matches
    status.value = matches.length ? 'idle' : 'empty'
  } catch {
    if (active === request) status.value = 'error'
  } finally {
    clearTimeout(timeout)
  }
}

function choose(code: string | null) {
  emit('select', code ?? '')
  input.value?.focus()
}
</script>

<template>
  <label :for="inputId" class="block text-xs font-medium text-neutral-600">
    {{ t('payroll.people.jmhz_evidence.address_point_code') }}
  </label>
  <SearchableSelect class="mt-1"
    :key="disabled ? 'readonly' : query"
    :model-value="terms.jmhz_workplace_address_point_code ?? null" :options="addressOptions"
    :clearable="Boolean(terms.jmhz_workplace_address_point_code)" :clear-label="t('payroll.people.jmhz_evidence.ruian_clear')"
    remote :disabled="disabled" accent="payroll"
    :loading="status === 'loading'" :loading-label="t('common.loading')"
    :no-results-label="status === 'error' ? t('payroll.people.jmhz_evidence.ruian_error') : t('payroll.people.jmhz_evidence.ruian_empty')"
    @update:model-value="choose"
  >
    <template #trigger="{ expanded, setOpen, listboxId, activeOptionId, onKey }">
      <input :id="inputId" ref="input" :value="terms.jmhz_workplace_address_point_code" :disabled="disabled"
        :class="[inputClass, 'block', !disabled && 'pr-16']" :aria-invalid="invalid" role="combobox" aria-autocomplete="none"
        :aria-expanded="expanded" :aria-controls="expanded ? listboxId : undefined" :aria-activedescendant="activeOptionId"
        inputmode="numeric" maxlength="9" autocomplete="off" data-test="jmhz-address-point"
        @input="setOpen(false); emit('select', ($event.target as HTMLInputElement).value)" @keydown="expanded && onKey($event)">
      <button v-if="!disabled" type="button"
        class="absolute right-0 top-1/2 inline-flex h-8 w-7 -translate-y-1/2 cursor-pointer items-center justify-center rounded-md text-neutral-500 hover:text-payroll-700 focus-visible:outline-payroll-500 disabled:cursor-not-allowed disabled:opacity-50"
        :title="t('payroll.people.jmhz_evidence.ruian_search')" :aria-label="t('payroll.people.jmhz_evidence.ruian_search')"
        aria-haspopup="listbox" :aria-expanded="expanded" :aria-controls="expanded ? listboxId : undefined"
        :disabled="!query" data-test="ruian-search" @click="expanded ? setOpen(false) : search(setOpen)">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.search" /></svg>
      </button>
    </template>
  </SearchableSelect>
  <p v-if="!disabled && !query" class="mt-1 text-xs text-neutral-500">{{ t('payroll.people.jmhz_evidence.ruian_hint') }}</p>
</template>
