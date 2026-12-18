<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'

defineEmits<{ convert: [] }>()

const { t } = useI18n()
</script>

<template>
  <div class="mt-1 flex flex-col items-start gap-1">
    <p class="text-xs text-danger-600" role="status">{{ t('invoice.text_row_zero_quantity') }}</p>
    <button type="button" :class="btnOutlineSm('neutral')" data-test="convert-to-text-item" @click="$emit('convert')">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
      {{ t('invoice.convert_to_text_row') }}
    </button>
  </div>
</template>
