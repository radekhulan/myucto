<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { settingsApi, type NaceCode } from '@/api/settings'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'

const props = defineProps<{
  modelValue: string | null
  selectedLabel?: string
  allowManual?: boolean
  inputId?: string
  ariaLabel?: string
  teleport?: boolean
  placeholder?: string
  noResultsLabel?: string
}>()
const emit = defineEmits<{ 'update:modelValue': [code: string | null, match?: NaceCode] }>()
const { t } = useI18n()

const items = ref<NaceCode[]>([])
const loading = ref(false)
const picked = ref<NaceCode>()
let searchId = 0

const options = computed(() => items.value.map(item => ({
  value: item.code,
  label: `${item.display} - ${item.name}`,
})))
const selected = computed(() => {
  const code = props.modelValue
  if (!code) return null
  const match = picked.value?.code === code ? picked.value : undefined
  return { value: code, label: props.selectedLabel ?? (match ? `${match.display} - ${match.name}` : code) }
})

async function search(query: string) {
  const id = ++searchId
  loading.value = true
  try {
    const matches = await settingsApi.searchNaceCodes(query, 25)
    if (id === searchId) items.value = matches
  } catch {
    if (id === searchId) items.value = []
  } finally {
    if (id === searchId) loading.value = false
  }
}

function pick(code: string | null) {
  picked.value = items.value.find(item => item.code === code)
  emit('update:modelValue', code, picked.value)
}

function parseManualCode(query: string): string | null | undefined {
  const code = query.trim()
  return /^\d{0,6}$/.test(code) ? code || null : undefined
}
</script>

<template>
  <SearchableSelect
    :model-value="modelValue"
    :options="options"
    :selected-option="selected"
    :loading="loading"
    :input-id="inputId"
    :aria-label="ariaLabel"
    :parse-custom-value="allowManual ? parseManualCode : undefined"
    :placeholder="placeholder ?? t('common.search')"
    :no-results-label="noResultsLabel ?? t('common.no_results')"
    :loading-label="t('common.loading')"
    :clear-label="t('common.bulk_clear')"
    :teleport="teleport"
    remote
    @search="search"
    @update:model-value="pick"
  />
</template>
