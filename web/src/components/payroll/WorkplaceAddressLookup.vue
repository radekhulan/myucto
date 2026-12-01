<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { btnOutline } from '@/components/ui/buttonStyles'
import type { PayrollEmploymentTermsPayload } from '@/api/payroll'
import { searchRuianAddresses, type RuianAddress } from '@/api/ruian'

const props = defineProps<{ terms: PayrollEmploymentTermsPayload }>()
const emit = defineEmits<{ select: [code: string] }>()
const { t } = useI18n()
const options = ref<RuianAddress[]>([])
const status = ref<'idle' | 'loading' | 'empty' | 'error'>('idle')
let active: AbortController | undefined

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
watch([() => props.terms, query, () => props.terms.jmhz_workplace_address_point_code], reset)
onBeforeUnmount(reset)

async function search() {
  reset()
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

function choose(code: string) {
  reset()
  emit('select', code)
}
</script>

<template>
  <div class="self-end space-y-1">
    <button type="button" :class="btnOutline('neutral')" :disabled="!query || status === 'loading'" data-test="ruian-search" @click="search">
      <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="10" cy="10" r="6" /><path d="m15 15 6 6" /></svg>
      {{ t('payroll.people.jmhz_evidence.ruian_search') }}
    </button>
    <p v-if="!query" class="text-xs text-neutral-500">{{ t('payroll.people.jmhz_evidence.ruian_hint') }}</p>
    <p v-if="status === 'loading'" role="status" class="text-xs text-neutral-500">{{ t('common.loading') }}</p>
    <p v-if="status === 'empty'" role="status" class="text-xs text-neutral-500">{{ t('payroll.people.jmhz_evidence.ruian_empty') }}</p>
    <p v-if="status === 'error'" role="status" class="text-xs text-danger-600">{{ t('payroll.people.jmhz_evidence.ruian_error') }}</p>
    <ul v-if="options.length" class="rounded-md border border-neutral-200 divide-y divide-neutral-200">
      <li v-for="option in options" :key="option.code">
        <button type="button" class="w-full px-3 py-2 text-left text-sm hover:bg-primary-50" @click="choose(option.code)">{{ option.address }}</button>
      </li>
    </ul>
  </div>
</template>
