<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { searchRuianAddresses, type RuianAddress } from '@/api/ruian'

// Kód adresního místa RÚIAN: napsaná adresa se hledá v ČÚZK, vybrané místo uloží kód.
// Číselný kód jde dál zadat i ručně.
const props = withDefaults(defineProps<{
  modelValue: string
  disabled?: boolean
  inputClass?: string
  inputId?: string
  invalid?: boolean
}>(), { disabled: false, inputClass: '', inputId: undefined, invalid: false })
const emit = defineEmits<{ 'update:modelValue': [code: string] }>()
const { t } = useI18n()

const options = ref<RuianAddress[]>([])
const chosen = ref<RuianAddress | null>(null)
const status = ref<'idle' | 'loading' | 'error'>('idle')
let active: AbortController | undefined

const code = computed(() => props.modelValue.trim() || null)
const selectOptions = computed(() => options.value.map(o => ({ value: o.code, label: o.address, secondary: o.code })))
const selectedOption = computed(() => {
  if (code.value === null) return null
  const known = chosen.value?.code === code.value ? chosen.value : options.value.find(o => o.code === code.value)
  return known ? { value: known.code, label: known.address, secondary: known.code } : { value: code.value, label: code.value }
})

function abort() {
  active?.abort()
  active = undefined
}
onBeforeUnmount(abort)

async function search(query: string) {
  abort()
  const text = query.trim()
  if (text.length < 3 || /^\d+$/.test(text)) {
    options.value = []
    status.value = 'idle'
    return
  }
  const request = new AbortController()
  active = request
  status.value = 'loading'
  const timeout = setTimeout(() => request.abort(), 10000)
  try {
    const matches = await searchRuianAddresses(text, request.signal)
    if (active !== request) return
    options.value = matches
    status.value = 'idle'
  } catch {
    if (active === request) {
      options.value = []
      status.value = 'error'
    }
  } finally {
    clearTimeout(timeout)
  }
}

function choose(value: string | null) {
  chosen.value = options.value.find(o => o.code === value) ?? null
  emit('update:modelValue', value ?? '')
}

function parseCode(query: string): string | null | undefined {
  const text = query.trim()
  if (text === '') return null
  return /^[1-9]\d{0,8}$/.test(text) ? text : undefined
}
</script>

<template>
  <SearchableSelect
    :model-value="code" :options="selectOptions" :selected-option="selectedOption"
    remote :loading="status === 'loading'" :loading-label="t('common.loading')"
    :no-results-label="status === 'error' ? t('common.ruian.error') : t('common.ruian.empty')"
    :placeholder="t('common.ruian.placeholder')" :clear-label="t('common.ruian.clear')"
    :disabled="disabled" :invalid="invalid" :input-class="inputClass" :input-id="inputId"
    :parse-custom-value="parseCode" wrap-options data-test="ruian-address-select"
    @search="search" @update:model-value="choose"
  />
</template>
