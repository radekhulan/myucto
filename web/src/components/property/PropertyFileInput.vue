<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { btnOutline } from '@/components/ui/buttonStyles'
import TabIcon from '@/components/ui/TabIcon.vue'

defineProps<{ label: string; accept: string; disabled?: boolean }>()
defineEmits<{ change: [event: Event] }>()
const { t } = useI18n()
</script>

<template>
  <label class="relative">
    <input type="file" class="peer sr-only" :accept="accept" :aria-label="label" :disabled="disabled" @change="$emit('change', $event)">
    <span :class="btnOutline('primary')" class="bg-surface peer-focus-visible:outline-2 peer-focus-visible:outline-primary-500 peer-disabled:cursor-default peer-disabled:opacity-50">
      <TabIcon name="upload" />{{ t('propertyRegistry.pickFile') }}
    </span>
  </label>
</template>
