<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { renderVarsymbolTemplate } from '@/utils/varsymbol'

const props = defineProps<{
  label: string
  personalNumber?: string | null
  disabled: boolean
  inputClass: string
}>()
const model = defineModel<string>({ required: true })
const { t } = useI18n()
const date = new Date()
const period = `${date.getMonth() + 1}/${date.getFullYear()}`
const preview = computed(() => {
  const pattern = model.value.trim()
  if (!pattern) return ''
  if (!/^(?:[0-9]|\{(?:YYYY|YY|MM|OSC|0,(?:[1-9]|10):OSC)\})+$/.test(pattern)) {
    return t('payroll.people.profile.symbol_invalid')
  }
  if (pattern.includes('OSC') && !/^[0-9]+$/.test(props.personalNumber ?? '')) {
    return t('payroll.people.profile.symbol_missing_number')
  }
  const dated = renderVarsymbolTemplate(pattern, date, 0)
  const value = dated.replace(/\{(?:0,([0-9]+):)?OSC\}/g, (_, width?: string) =>
    (props.personalNumber ?? '').padStart(Number(width ?? 0), '0'))
  return value.length > 10
    ? t('payroll.people.profile.symbol_too_long')
    : t('payroll.people.profile.symbol_preview', { period, value })
})
</script>
<template>
  <label class="block text-sm font-medium text-neutral-700">
    {{ label }}
    <input v-model="model" type="text" maxlength="80" autocomplete="off" :disabled="disabled" :class="inputClass">
    <span v-if="preview" aria-live="polite" class="block text-xs font-normal text-neutral-600">{{ preview }}</span>
  </label>
</template>
