<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { AiAssistantContext } from '@/api/aiAssistant'
import { useAssistantEntry } from '@/composables/useAssistantEntry'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import AiAssistantContextModal from './AiAssistantContextModal.vue'

defineOptions({ inheritAttrs: false })
const props = defineProps<{ context: AiAssistantContext; label?: string; origin?: string; actionLabel?: string; disabled?: boolean; selectionCount?: number }>()
const { t } = useI18n()
const { entry, canAsk, open, close } = useAssistantEntry()
const selectionLimit = 10
</script>

<template>
  <span v-if="canAsk && (selectionCount ?? 0) > selectionLimit" class="text-xs text-warning-700" role="status">
    {{ t('accounting.ai_assistant.context.batch_limit', { count: selectionLimit }) }}
  </span>
  <button v-else-if="canAsk" v-bind="$attrs" type="button" :class="btnOutlineSm('primary')" :disabled="disabled"
    data-test="ai-context-entry" @click="open(props.context, label, origin)">
    <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.help" /></svg>
    {{ actionLabel || t('accounting.ai_assistant.context.explain') }}
  </button>
  <AiAssistantContextModal v-if="entry" :entry="entry" @close="close" />
</template>
