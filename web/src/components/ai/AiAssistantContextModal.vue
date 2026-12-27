<script setup lang="ts">
import { defineAsyncComponent } from 'vue'
import { useI18n } from 'vue-i18n'
import Modal from '@/components/ui/Modal.vue'
import type { AiAssistantEntry } from '@/utils/aiAssistantContext'

const AiAssistant = defineAsyncComponent(() => import('@/pages/accounting/AiAssistant.vue'))
const { t } = useI18n()
defineProps<{ entry: AiAssistantEntry }>()
defineEmits<{ close: [] }>()
</script>

<template>
  <Modal :title="t('accounting.ai_assistant.title')" width-class="max-w-3xl" @close="$emit('close')">
    <AiAssistant :entry="entry" @close="$emit('close')" />
  </Modal>
</template>
