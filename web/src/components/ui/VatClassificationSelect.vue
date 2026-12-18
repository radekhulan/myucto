<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { VatClassification } from '@/api/vatClassifications'
import SearchableSelect from './SearchableSelect.vue'

const props = withDefaults(defineProps<{
  modelValue?: string | null
  classifications: VatClassification[]
  placeholder: string
  noneLabel?: string
  clearable?: boolean
  inputId?: string
  inputClass?: string
  ariaLabel?: string
  disabled?: boolean
}>(), { clearable: true })
const emit = defineEmits<{ 'update:modelValue': [value: string | null] }>()
const { t } = useI18n()

const options = computed(() => {
  const values = props.classifications.map(c => {
    const lines = [c.dphdp3_line, c.dphdp3_line_secondary].filter(Boolean).join(', ')
    const detail = t('vat_classifications.report_targets', { lines: lines || '–', section: c.kh_section || '–' })
    return { value: c.code, label: c.code, secondary: c.label, title: [c.code, c.label, detail].join('\n') }
  })
  if (props.noneLabel) values.unshift({ value: 'none', label: props.noneLabel, secondary: '', title: props.noneLabel })
  return values
})
const selected = computed(() => options.value.find(o => o.value === props.modelValue)
  ?? (props.modelValue ? { value: props.modelValue, label: props.modelValue, title: props.modelValue } : null))
</script>

<template>
  <SearchableSelect :model-value="modelValue || null" :options="options" :selected-option="selected"
    :input-id="inputId" :input-class="inputClass" :aria-label="ariaLabel || placeholder"
    :placeholder="placeholder" :disabled="disabled" :title="selected?.title || placeholder"
    :clearable="clearable" teleport wrap-options close-when-hidden
    @update:model-value="emit('update:modelValue', $event)">
    <template #option="{ option }">
      <strong class="block break-words">{{ option.label }}</strong>
      <span class="block whitespace-normal break-words text-xs">{{ option.secondary }}</span>
    </template>
  </SearchableSelect>
</template>
