<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { AiAssistantStatus } from '@/api/aiAssistant'
import { ICONS } from '@/components/ui/buttonStyles'

const props = defineProps<{ sources?: AiAssistantStatus['sources']; loading?: boolean }>()
const { t } = useI18n()
const items = computed(() => [
  { key: 'manual', icon: ICONS.book, state: props.sources?.manual },
  { key: 'data', icon: ICONS.table, state: props.sources?.data },
  { key: 'attachments', icon: ICONS.doc, state: props.sources?.attachments },
])
</script>

<template>
  <ul class="flex flex-wrap gap-1.5 text-xs" :aria-label="t('accounting.ai_assistant.availability.heading')" data-test="ai-source-availability">
    <li v-for="source in items" :key="source.key" class="inline-flex items-center gap-1 rounded-full px-2 py-1"
      :class="loading || source.state === undefined ? 'bg-neutral-100 text-neutral-600' : source.state ? 'bg-success-50 text-success-700' : 'bg-warning-50 text-warning-700'">
      <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="source.icon" /></svg>
      {{ t(`accounting.ai_assistant.availability.${source.key}`) }}
      <span>{{ t(`accounting.ai_assistant.availability.${loading ? 'checking' : source.state === undefined ? 'unknown' : source.state ? 'available' : 'unavailable'}`) }}</span>
    </li>
  </ul>
</template>
