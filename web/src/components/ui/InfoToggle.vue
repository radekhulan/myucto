<script setup lang="ts">
import { useI18n } from 'vue-i18n'

const props = withDefaults(defineProps<{
  controls: string
  label?: string
  variant?: 'icon' | 'link'
}>(), { label: undefined, variant: 'icon' })

const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
</script>

<template>
  <button v-if="props.variant === 'icon'" type="button" data-test="info-toggle"
    class="cursor-pointer inline-flex items-center justify-center w-5 h-5 rounded-full align-middle text-neutral-400 hover:text-primary-600 focus-visible:outline-2 focus-visible:outline-primary-500"
    :class="open ? 'text-primary-600' : ''"
    :aria-expanded="open" :aria-controls="props.controls"
    :title="props.label ?? t('common.field_hint_show')" :aria-label="props.label ?? t('common.field_hint_show')"
    @click="open = !open">
    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
      <circle cx="12" cy="12" r="9" />
      <path stroke-linecap="round" stroke-linejoin="round" d="M12 11v5m0-8h.01" />
    </svg>
  </button>
  <button v-else type="button" data-test="info-toggle"
    class="cursor-pointer text-primary-600 hover:underline focus-visible:outline-2 focus-visible:outline-primary-500"
    :aria-expanded="open" :aria-controls="props.controls" @click="open = !open">
    {{ open ? t('common.field_hint_less') : t('common.field_hint_more') }}
  </button>
</template>
